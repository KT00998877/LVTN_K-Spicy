"""
Chat service - orchestrates AI chat processing with RAG and business tools.
"""
from __future__ import annotations

import asyncio

import re
from typing import Any, Optional

from loguru import logger

from core.gemini_provider import (
    GeminiProvider,
    FunctionCallResult,
    get_gemini_provider,
)
from core.retrieval import HybridRetriever, create_retriever
from core.laravel_client import (
    ToolRegistry,
    ToolExecutor,
    ToolResult,
    get_tool_registry,
    get_tool_executor,
)
from knowledge_base.loader import KnowledgeBaseLoader, get_kb_loader
from prompts.chat_prompts import RAG_SYSTEM_PROMPT, TOOL_CALL_SYSTEM_PROMPT
from prompts.base_rules import BASE_RULES
from prompts.conversation import format_conversation_history
from services.reservation_chat import is_reservation_followup, reservation_reply
from services.chat_request import (
    CART_ITEM_PROMPT,
    CART_NOODLE_PROMPT,
    CART_QUANTITY_PROMPT,
    CART_SIZE_PROMPT,
    CART_SIZE_REMINDER,
    CART_SPICE_PROMPT,
    CartLine,
    cart_command_body,
    menu_name_key,
    named_menu_query,
    normalize_chat_text,
    normalize_diacritics,
    parse_cart_lines,
    promotion_query_tool,
    single_cart_draft,
    split_chat_clauses,
)


# ============================================================================
# Intent detection helpers (module-level so both ChatService and
# BusinessToolService can use them)
# ============================================================================

def tokenize(msg: str) -> list[str]:
    """
    Split message into word tokens for accurate keyword matching.

    Vietnamese diacritics are normalized so "hi" matches "hì", "hỉ" etc.
    """
    normalized = normalize_diacritics(msg)
    cleaned = "".join(ch if (ch.isalnum() or ch.isspace()) else " " for ch in normalized)
    return cleaned.split()


def matches_whole_word(text: str, keyword: str, tokens: list[str]) -> bool:
    """
    Check if keyword matches as whole word in tokenized text.

    Args:
        text: Original lowercase text (diacritics normalized)
        keyword: Keyword to match (diacritics normalized)
        tokens: Pre-tokenized word list

    Returns:
        True if keyword found as whole word (not substring)
    """
    normalized_text = normalize_diacritics(text)
    normalized_keyword = normalize_diacritics(keyword)

    # Multi-word keyword: check in joined stream
    if " " in normalized_keyword:
        return normalized_keyword in normalized_text
    # Single word: check in tokens list (word boundary)
    return normalized_keyword in tokenize(text)


# ---------------------------------------------------------------------------
# Reservation intent helpers
#
# "đặt bàn" (2 words) and "datban" / "dat-ban" (1 token) must all be
# recognised, otherwise "/datban" falls through to "unknown" and the bot
# answers with generic text instead of offering the booking form.
# ---------------------------------------------------------------------------

# Words that mean the customer is ASKING ABOUT the process, not asking to book.
_RESERVATION_QUESTION_WORDS = frozenset({
    "nhu the nao", "cach", "huong dan", "thu tu", "quy trinh",
})


def _reservation_tokens(tokens: list[str]) -> bool:
    """True when the message mentions booking at all."""
    stream = " ".join(tokens)
    return bool(re.search(r"\bdat\s+(?:\d+|(?:giup|ho)\s+(?:minh|toi|em))\s+(?:ban|cho)\b", stream)) or any(
        marker in stream
        for marker in ("dat ban", "datban", "dat-ban", "dat cho", "datcho",
                       "booking", "book ban", "reserve", "reservation")
    )


def is_reservation_question(message: str, tokens: list[str]) -> bool:
    """True when the customer only asks HOW to book (answer with words)."""
    if not _reservation_tokens(tokens):
        return False
    normalized = normalize_diacritics(message)
    for phrase in _RESERVATION_QUESTION_WORDS:
        if phrase in normalized:
            return True
    return False


def is_reservation_request(message: str, tokens: list[str]) -> bool:
    """True when the customer wants to book a table (open the form)."""
    normalized = normalize_chat_text(message)
    if re.search(r"\bcòn bàn\b", message, re.IGNORECASE) or re.search(
        r"\b(?:lich trong|kiem tra ban trong|xem ban trong|"
        r"con ban (?:trong khong|cho \d+ nguoi|(?:luc )?\d{1,2}(?:[h:]\d{0,2}| gio))|"
        r"(?:hom nay|ngay mai|mai|toi nay|\d{1,2}h(?:\d{2})?)\s+con ban)\b",
        normalized,
    ):
        return True
    if not _reservation_tokens(tokens):
        return False
    # "How do I book?" is a question, not a booking request.
    if is_reservation_question(message, tokens):
        return False
    # A booking intent with no concrete detail still opens the form — the
    # customer fills the details in the form itself.
    return True


def is_negated_cart_request(message: str) -> bool:
    normalized = normalize_chat_text(message)
    if re.search(
        r"\b(?:khong|chua|dung)\s+(?:(?:muon|can)\s+)?"
        r"(?:(?:them|mua|order|goi|cho minh)\s+(?=\d|mon\b)|them\b[^;,.?!]*\bvao gio\b)",
        normalized,
    ):
        return True
    return bool(re.search(r"\b(?:dung (?:thuc hien|lam|xu ly)|huy (?:yeu cau|thao tac|gio)|khong can nua|thoi bo qua)\b", normalized) and (
        re.search(r"\bgio(?: hang)?\b", normalized)
        or any(cart_command_body(clause) is not None for clause in split_chat_clauses(normalized))
    ))


_MENU_AVAILABILITY = re.compile(r"(?:quan\s+)?co ban (?P<name>.+?) khong(?: a| nhi| vay)?[?!. ]*")
_TABLE_AVAILABILITY = re.compile(
    r"\b(?:con|het|khong con)\s+(?:ban|cho)(?: trong| trong)?\b"
    r"|\b(?:ban|cho)\s+(?:trong|con trong)\b"
    r"|\b\d{1,2}\s*(?:nguoi|khach)\b(?=[^?!.]*\b(?:con|trong|duoc|khong|chua|cho|hom nay|toi nay|ngay mai|\d{1,2}\s*(?:h|gio))\b)"
)

_INGREDIENT_ASK = re.compile(
    r"\bco\s+(?P<ingredient>hanh|toi|ot|pho mai|trung|thit|tom|muc|ga|bo|hai san|xuc xich|kim chi|banh gao)\b"
    r"|\b(?:khong an duoc|di ung|khong dung duoc)\s+(?P<avoid>hanh|toi|ot|pho mai|trung|thit|tom|muc|ga|bo|hai san|xuc xich|kim chi|banh gao)\b"
)
_INGREDIENT_DISH_ASK = re.compile(r"^(?:mon\s+)?(?P<dish>.+?)\s+(?:co|gom)\s+(?:gi|nhung gi)[?!. ]*$")
_INGREDIENT_GENERIC_DISHES = {
    "menu", "thuc don", "quan", "nha hang", "hom nay", "gi", "mon nao", "mon gi", "co", "khong",
}


def is_ingredient_question(message: str) -> bool:
    """Questions about what a dish contains, answered from the recipe data."""
    normalized = normalize_chat_text(message)
    if re.search(r"\b(?:nguyen lieu|thanh phan)\b", normalized) or _INGREDIENT_ASK.search(normalized):
        return True
    match = _INGREDIENT_DISH_ASK.match(normalized.strip())
    return bool(match and match.group("dish").strip() not in _INGREDIENT_GENERIC_DISHES)


def _ingredient_summary(ingredients: Any) -> str:
    """Join the ingredient list returned by Laravel into a short Vietnamese phrase."""
    if not isinstance(ingredients, list):
        return ""
    names = [str(item.get("name", "")).strip() for item in ingredients if isinstance(item, dict) and item.get("name")]
    return ", ".join(dict.fromkeys(names))


_CHEAPEST_NOODLES = re.compile(r"(?:mon )?mi cay re nhat(?: la)?(?: gia)?(?: bao nhieu)?(?: vay| a)?[?!. ]*")


def detect_intent(message: str) -> str:
    """
    Simple keyword-based intent detection with accurate word matching.

    Uses tokenization to prevent substring matches (e.g., "hi" in "nhiều").
    Priority: more specific intents are checked first, greetings last.
    """
    msg_lower = message.lower()
    normalized = normalize_chat_text(message)
    tokens = tokenize(normalized)
    if is_negated_cart_request(message):
        return "unknown"
    cart_mention = "giỏ" in msg_lower or re.search(r"\b(?:gio hang|vao gio|xem gio)\b", normalized)

    # Specific actions take precedence over dish names and generic price words.
    if cart_command_body(normalized) is not None:
        return "add_to_cart"
    if cart_mention:
        return "add_to_cart" if re.search(r"\b(?:them|cho)\b", normalized) else "get_cart"
    if re.search(r"\b(?:flash[ -]?sale|khuyen mai|uu dai|voucher|giam gia)\b", normalized):
        return "get_promotion"
    # A question about the process ("đặt bàn như thế nào") is answered in
    # words; a booking request opens the form. Check the question first —
    # "đặt bàn" alone is a substring of both.
    if is_reservation_question(message, tokens):
        return "reservation_info"
    if is_reservation_request(message, tokens):
        return "make_reservation"

    # Price queries
    if _CHEAPEST_NOODLES.fullmatch(normalized.strip()):
        return "get_price"
    price_keywords = ["giá", "bao nhiêu", "price", "tiền", "nhiều tiền"]
    if any(matches_whole_word(normalized, k, tokens) for k in price_keywords):
        return "get_price"

    # Menu queries
    if _MENU_AVAILABILITY.fullmatch(normalized.strip()):
        return "get_menu"
    # Table availability for a party size / time is a reservation check, not a menu search.
    if _TABLE_AVAILABILITY.search(normalized):
        return "make_reservation"
    # Ingredient questions ("món nào có hành", "thành phần món này") need the recipe data.
    if is_ingredient_question(message):
        return "ask_ingredient"
    menu_keywords = ["menu", "thực đơn", "danh mục", "món", "món gì", "có gì"]
    if any(matches_whole_word(msg_lower, k, tokens) for k in menu_keywords):
        return "get_menu"
    if re.search(r"\b(?:mua|an|chon)\s+gi\b", normalized):
        return "get_menu"
    if re.search(r"\bcon(?: hang)? khong\b", normalized):
        return "get_menu"

    # Cart queries
    cart_keywords = ["cart"]
    if any(matches_whole_word(msg_lower, k, tokens) for k in cart_keywords):
        return "get_cart"

    # Add to cart
    add_cart_keywords = ["thêm vào giỏ", "cho vào giỏ"]
    if any(matches_whole_word(msg_lower, k, tokens) for k in add_cart_keywords):
        return "add_to_cart"

    # Reservation
    reservation_keywords = ["đặt bàn", "booking", "reserve", "đặt chỗ"]
    if any(matches_whole_word(msg_lower, k, tokens) for k in reservation_keywords):
        return "make_reservation"

    # Order tracking
    order_keywords = ["đơn hàng", "theo dõi đơ"]
    if any(matches_whole_word(msg_lower, k, tokens) for k in order_keywords):
        return "track_order"

    # Info queries
    info_keywords = ["ở đâu", "địa chỉ", "số điện thoại", "hotline", "mở cửa", "giờ", "sdt"]
    if any(matches_whole_word(message, keyword, tokens) for keyword in info_keywords):
        return "get_info"

    # Promotion queries
    promo_keywords = ["khuyến mãi", "voucher", "giảm giá", "promotion", "deal"]
    if any(matches_whole_word(msg_lower, k, tokens) for k in promo_keywords):
        return "get_promotion"

    # Greetings - check LAST (only if no other keywords matched)
    # "hi" won't match "nhiều", "bôi", "thi" etc.
    greeting_keywords = ["hi", "hello", "xin chào", "hey", "alo"]
    if any(matches_whole_word(msg_lower, k, tokens) for k in greeting_keywords):
        return "greet_user"
    # "chào" needs special handling for Vietnamese diacritics
    if "chào" in message or "chao" in normalized:
        return "greet_user"

    # Default
    return "unknown"


def detect_intents(message: str) -> list[str]:
    """Detect distinct intents in clauses without changing the public intent field."""
    intents = [detect_intent(clause) for clause in split_chat_clauses(message)]
    return list(dict.fromkeys(intent for intent in intents if intent != "unknown"))


def cart_write_issue(message: str) -> Optional[str]:
    """Require a clear cart command with quantity and named item."""
    normalized = normalize_diacritics(message)
    if is_negated_cart_request(message):
        return "not_requested"
    draft = single_cart_draft(message)
    if draft is not None:
        if draft.spicy_level is not None and draft.spicy_level > 7:
            return "invalid_spice"
        if draft.name == "mi cay":
            return "missing_item"
        if draft.quantity is None or not 1 <= draft.quantity <= 99:
            return "missing_quantity"
        if draft.needs_item:
            return "missing_item"
        return None
    if not re.search(r"\b(?:them|cho)\b.*\bgio(?:\s+hang)?\b", normalized):
        return "not_requested"
    match = re.search(
        r"\b(?:them|cho)\s+(\d+)\s+(?:(?:phan|suat|mon|cai)\s+)?(.+?)\s+(?:vao\s+)?gio(?:\s+hang)?\b",
        normalized,
    )
    if not match or not 1 <= int(match.group(1)) <= 99:
        return "missing_quantity"
    item = match.group(2).strip()
    if re.match(r"^(?:mon|cai|no|do|nay)(?:\s|$)", item) or item in {"mi cay", "topping", "vao"}:
        return "missing_item"
    return None


def retrieval_query(message: str) -> str:
    """Expand short address/phone queries without changing the user's message."""
    normalized = normalize_diacritics(message).strip()
    if normalized in {"dia chi", "dia chi quan"}:
        return "địa chỉ nhà hàng K-Spicy"
    if normalized in {"sdt", "so dien thoai"}:
        return "số điện thoại hotline nhà hàng K-Spicy"
    return message


def is_high_spice_preference(message: str) -> bool:
    """Recognize a request for spicy recommendations, not a menu default level."""
    words = set(tokenize(message))
    return (
        "cay" in words
        and bool(words & {"nhieu", "lam", "rat", "manh", "thich"})
        and not bool(words & {"khong", "hong", "it", "chua", "chang"})
        and not bool(words & {"them", "mua", "dat", "gio", "order"})
    )


# ============================================================================
# Chat Service (Phase C2 - RAG)
# ============================================================================

class ChatService:
    """
    Service for processing chat messages with RAG support.
    
    Phase C2 features:
    - RAG retrieval from Knowledge Base
    - Hybrid search (BM25)
    - Context-enhanced responses
    - Multi-turn conversation with history
    """

    # Intent detection configuration
    GREETING_WORDS = ["chào", "hello", "xin chào", "hey", "alo"]
    GREETING_PATTERNS = [r"\bchào\b", r"\bhello\b", r"\bhi\b", r"\bxin\s*chào\b", r"\bhey\b", r"\balo\b"]

    def __init__(
        self,
        gemini: Optional[GeminiProvider] = None,
        retriever: Optional[HybridRetriever] = None,
        kb_loader: Optional[KnowledgeBaseLoader] = None,
    ):
        """
        Initialize chat service.
        
        Args:
            gemini: Gemini provider instance
            retriever: Hybrid retriever instance
            kb_loader: Knowledge base loader instance
        """
        self._gemini = gemini or get_gemini_provider()
        self._retriever = retriever
        self._kb_loader = kb_loader or get_kb_loader()
        
        # Initialize retriever if not provided
        if self._retriever is None:
            try:
                self._retriever = create_retriever(top_k=5)
                logger.info("RAG retriever initialized")
            except Exception as e:
                logger.warning(f"Failed to initialize retriever: {e}")

    async def _build_rag_context(self, query: str) -> str:
        """
        Build RAG context from knowledge base (async).
        
        Args:
            query: User query string
            
        Returns:
            Formatted context string
        """
        if not self._retriever:
            return ""
        
        try:
            # Use await directly since this is async
            results = await self._retriever.retrieve(retrieval_query(query), top_k=5)
            
            if not results:
                return ""
            
            # Format context
            context_parts = []
            for i, result in enumerate(results, 1):
                chunk = result.chunk
                context_parts.append(
                    f"[{i}] ({chunk.type}) {chunk.text}"
                )
            
            return "\n\n".join(context_parts)
            
        except Exception as e:
            logger.warning(f"Error building RAG context: {e}")
            return ""

    async def _get_retrieval_info(self, query: str) -> dict[str, Any]:
        """
        Get retrieval info for response metadata.
        
        Args:
            query: User query string
            
        Returns:
            Retrieval metadata dict
        """
        if not self._retriever:
            return {}
        
        try:
            results = await self._retriever.retrieve(retrieval_query(query), top_k=5)
            
            return {
                "chunks_used": len(results),
                "sources": list(set(r.source for r in results)),
                "citations": [
                    {
                        "id": i + 1,
                        "text": r.chunk.text[:100] + "..." if len(r.chunk.text) > 100 else r.chunk.text,
                        "source": r.chunk.type,
                        "score": round(r.score, 3),
                    }
                    for i, r in enumerate(results)
                ],
            }
        except Exception as e:
            logger.warning(f"Error getting retrieval info: {e}")
            return {}

    def _build_system_prompt(
        self,
        query: str,
        context: str,
        messages: Optional[list[dict]] = None,
    ) -> str:
        """
        Build system prompt with RAG context and conversation history.

        Args:
            query: User query string
            context: Pre-fetched context string
            messages: Optional conversation history

        Returns:
            Complete system prompt
        """
        # Format conversation history if provided
        history_section = ""
        if messages:
            history_formatted = format_conversation_history(messages)
            if history_formatted:
                history_section = f"\n\n{history_formatted}\n\nCâu hỏi hiện tại: {query}"
        else:
            history_section = f"\n\nCâu hỏi của khách: {query}"

        return RAG_SYSTEM_PROMPT.format(
            BASE_RULES=BASE_RULES,
            context=context or "(Không có thông tin tham khảo)",
            query=query,
        ) + history_section

    async def process_message(
        self,
        session_id: str,
        message: str,
        system_prompt: Optional[str] = None,
        use_rag: bool = True,
        messages: Optional[list[dict]] = None,
    ) -> dict[str, Any]:
        """
        Process a chat message and return response.

        Args:
            session_id: Session identifier
            message: User message
            system_prompt: Optional system prompt override
            use_rag: Whether to use RAG (default True)
            messages: Conversation history for multi-turn context

        Returns:
            Dict with intent, reply, model, latency_ms, retrieval info
        """
        if not self._gemini.is_configured:
            logger.error("Gemini provider not configured")
            return {
                "intent": "error",
                "reply": "Dịch vụ AI chưa được cấu hình. Vui lòng liên hệ quản trị viên.",
                "model": self._gemini.model_name,
                "latency_ms": 0,
            }

        # Get RAG context if enabled
        rag_context = ""
        retrieval_info = {}

        if use_rag and system_prompt is None:
            rag_context = await self._build_rag_context(message)
            retrieval_info = await self._get_retrieval_info(message)
            prompt = self._build_system_prompt(message, rag_context, messages)
            system_instruction = None
        elif system_prompt:
            prompt = message
            system_instruction = system_prompt
        else:
            prompt = message
            system_instruction = None

        # Generate response (temperature 0.6 for consistent, factual responses)
        result = await asyncio.to_thread(self._gemini.generate,
            prompt=prompt,
            system_instruction=system_instruction,
            temperature=0.6,
        )

        if result.error:
            logger.warning(f"Gemini generation error: {result.error}")
            return {
                "intent": "error",
                "reply": f"Lỗi khi xử lý yêu cầu: {result.error}",
                "model": result.model,
                "latency_ms": result.latency_ms,
            }

        # Simple intent detection
        intent = self._simple_intent_detection(message)

        # Build response
        response = {
            "intent": intent,
            "reply": result.text,
            "model": result.model,
            "latency_ms": result.latency_ms,
            "input_tokens": result.input_tokens,
            "output_tokens": result.output_tokens,
        }

        # Add retrieval info if RAG was used
        if use_rag and retrieval_info:
            response["retrieval"] = {
                "chunks_used": retrieval_info.get("chunks_used", 0),
                "sources": retrieval_info.get("sources", []),
            }
            response["citations"] = retrieval_info.get("citations", [])

        return response

    async def process_structured(
        self,
        session_id: str,
        message: str,
        system_prompt: Optional[str] = None,
    ) -> dict[str, Any]:
        """
        Process chat with structured JSON output.
        
        Args:
            session_id: Session identifier
            message: User message
            system_prompt: Optional system prompt
            
        Returns:
            Dict with intent, reply, confidence, model, latency_ms
        """
        if not self._gemini.is_configured:
            logger.error("Gemini provider not configured")
            return {
                "intent": "error",
                "reply": "Dịch vụ AI chưa được cấu hình.",
                "confidence": 0.0,
                "model": self._gemini.model_name,
                "latency_ms": 0,
            }

        # Define response schema
        response_schema = {
            "type": "object",
            "properties": {
                "intent": {
                    "type": "string",
                    "description": "Detected intent (greet_user, get_info, get_menu, unknown)",
                },
                "reply": {
                    "type": "string",
                    "description": "Generated reply text",
                },
                "confidence": {
                    "type": "number",
                    "description": "Confidence score 0-1",
                },
            },
            "required": ["intent", "reply", "confidence"],
        }

        # Generate structured response
        result = await asyncio.to_thread(self._gemini.generate_structured,
            prompt=message,
            response_schema=response_schema,
            system_instruction=system_prompt,
            temperature=0.3,
        )

        if result.error:
            logger.warning(f"Gemini structured error: {result.error}")
            return {
                "intent": "error",
                "reply": f"Lỗi khi xử lý: {result.error}",
                "confidence": 0.0,
                "model": result.model,
                "latency_ms": result.latency_ms,
            }

        return {
            "intent": result.data.get("intent", "unknown"),
            "reply": result.data.get("reply", ""),
            "confidence": result.data.get("confidence", 0.0),
            "model": result.model,
            "latency_ms": result.latency_ms,
        }

    @staticmethod
    def _normalize_diacritics(text: str) -> str:
        """Normalize Vietnamese diacritics for matching."""
        return normalize_diacritics(text)

    @staticmethod
    def _tokenize(msg: str) -> list[str]:
        """Split message into word tokens for accurate keyword matching."""
        return tokenize(msg)

    @staticmethod
    def _matches_whole_word(text: str, keyword: str, tokens: list[str]) -> bool:
        """Check if keyword matches as whole word in tokenized text."""
        return matches_whole_word(text, keyword, tokens)

    def _simple_intent_detection(self, message: str) -> str:
        """
        Simple keyword-based intent detection with accurate word matching.
        """
        return detect_intent(message)


# =============================================================================
# Business Tool Service (Phase C3)
# =============================================================================

class BusinessToolService:
    """
    Service for executing business tools via Laravel API.
    
    Phase C3: Integrates AI service with Laravel backend business logic.
    """

    # Shown when a write tool is awaiting the customer's confirmation. Laravel
    # renders the confirmation card separately, so this text only needs to tell
    # the customer what the card below is for.
    _CONFIRMATION_PROMPT = (
        "Mình đã chuẩn bị xong thông tin. Bạn xem lại phần bên dưới và bấm "
        "Xác nhận để mình thực hiện nhé."
    )

    def __init__(
        self,
        gemini: Optional[GeminiProvider] = None,
        tool_registry: Optional[ToolRegistry] = None,
        tool_executor: Optional[ToolExecutor] = None,
    ):
        self._gemini = gemini or get_gemini_provider()
        self._tool_registry = tool_registry or get_tool_registry()
        self._tool_executor = tool_executor or get_tool_executor()

    def _build_tool_prompt(self, query: str, tools_only: bool = False) -> tuple[str, list[dict]]:
        """
        Build prompt with available tools for Gemini function calling.
        
        Args:
            query: User query
            tools_only: If True, only include tool instructions (no RAG)
            
        Returns:
            Tuple of (system_prompt, tool_declarations)
        """
        # Offer the union of tools needed by each recognized intent.
        tool_sets = {
            'get_menu': {'menu_lookup', 'menu_item_detail'},
            'ask_ingredient': {'menu_lookup', 'menu_item_detail'},
            'get_price': {'menu_lookup', 'menu_item_detail'},
            'add_to_cart': {'menu_lookup', 'menu_item_detail', 'cart_add_item'},
            'get_promotion': {'promotion_list', 'flash_sale_list', 'voucher_preview'},
            'make_reservation': {'reservation_options', 'reservation_availability'},
            'reservation_info': {'reservation_options'},
            'get_cart': {'cart_view'},
            'track_order': {'order_list', 'order_detail'},
        }
        intents = detect_intents(query)
        relevant = set().union(*(tool_sets.get(intent, set()) for intent in intents))
        if not relevant:
            relevant = {tool['name'] for tool in self._tool_registry.get_all_tools()}
        if cart_write_issue(query) is not None:
            relevant.discard('cart_add_item')
        tool_declarations = [tool for tool in self._tool_registry.get_all_tools()
                             if tool['name'] in relevant]

        # Get tool list for system prompt
        tool_list = []
        for tool in self._tool_registry._tools.values():
            if tool.name in relevant:
                tool_list.append(f"- {tool.name}: {tool.description}")

        tool_list_str = "\n".join(tool_list) if tool_list else "Không có công cụ khả dụng."

        # Build tool declarations for Gemini
        # System prompt
        system_prompt = TOOL_CALL_SYSTEM_PROMPT.format(
            BASE_RULES=BASE_RULES,
            tool_list=tool_list_str,
        )

        return system_prompt, tool_declarations

    async def process_with_tools(
        self,
        message: str,
        user_id: Optional[int] = None,
        user_token: Optional[str] = None,
        session_id: Optional[str] = None,
        use_rag: bool = False,
        messages: Optional[list[dict]] = None,
        max_tool_rounds: int = 2,
    ) -> dict[str, Any]:
        """
        Process message with function calling capability.

        Runs a bounded function-calling loop: the model may call tools, the
        results are fed back, and it may call more tools. This lets a single
        customer turn answer compound questions ("mì cay bò còn không, giá
        bao nhiêu, thêm vào giỏ cho tôi") without extra round-trips.

        Args:
            message: User message
            user_id: User ID for auth
            user_token: Sanctum token for auth
            session_id: Session ID for logging
            use_rag: Whether to combine with RAG
            messages: Conversation history for multi-turn context
            max_tool_rounds: Max tool execution rounds (default 2)

        Returns:
            Dict with intent, reply, tool_calls, confirmation_required, etc.
        """
        intent = detect_intent(message)
        intents = detect_intents(message)
        compound = len(intents) > 1
        write_issue = cart_write_issue(message)
        if intent == "add_to_cart" and not compound:
            draft = single_cart_draft(message)
            if write_issue == "invalid_spice":
                reply = CART_SPICE_PROMPT
            elif write_issue == "missing_item":
                reply = CART_NOODLE_PROMPT if draft and draft.name == "mi cay" else CART_ITEM_PROMPT
            elif write_issue == "missing_quantity":
                reply = CART_QUANTITY_PROMPT if draft and not draft.needs_item else "Bạn muốn thêm món nào và bao nhiêu phần?"
                if draft and draft.spicy_level is not None:
                    reply = f"Cấp cay {draft.spicy_level} nhé. {reply}"
                if draft and draft.quantity is not None:
                    reply += " Mỗi món từ 1 đến 99 phần."
            else:
                reply = None
            if reply:
                return {"intent": "unknown", "reply": reply, "model": "live-api"}
        if not compound and (intent == "make_reservation" or is_reservation_followup(message, messages or [])):
            return await reservation_reply(message, messages or [], self._tool_executor)
        if not compound and not user_token and intent in {"get_cart", "add_to_cart", "track_order"}:
            return {"intent": intent, "reply": "Bạn vui lòng đăng nhập để sử dụng chức năng này nhé.", "model": "live-api"}
        if intent == "get_cart" and not compound:
            answer = await self._read_only_fallback(message, user_id, user_token)
            return answer or {"intent": "error", "reply": "Chưa lấy được giỏ hàng. Vui lòng thử lại.", "model": "live-api"}

        normalized_message = normalize_diacritics(message)
        lookup = normalize_chat_text(message).strip()
        availability_query = _MENU_AVAILABILITY.fullmatch(lookup)
        if not compound and (availability_query or _CHEAPEST_NOODLES.fullmatch(lookup)):
            name = None
            if availability_query:
                original_name = re.fullmatch(
                    r"(?:qu[aá]n\s+)?c[oó] b[aá]n (.+?) (?:kh[oô]ng|ko|hok|khum)(?:\s+[^?!. ]+)?[?!. ]*",
                    message.strip(), re.IGNORECASE,
                )
                name = original_name[1] if original_name else availability_query["name"]
            return await self._answer_menu_question(name, user_id, user_token)
        menu_intents = {"get_menu", "get_price"}
        if (
            intent in menu_intents
            and set(intents) <= menu_intents
            and re.search(r"\b(?:(?:khong|ko|k|hong)\s+(?:an\s+(?:duoc\s+)?)?cay|an cay kem)\b", normalized_message)
            and re.search(r"\b(?:tu van|goi y|gioi thieu|mon (?:nao|gi|khong cay|ko cay|k cay|hong cay))\b", normalized_message)
        ):
            return await self._recommend_non_spicy(normalized_message, user_id, user_token)

        if not compound and intent == "get_promotion" and (
            "flash sale" in normalized_message or "flash-sale" in normalized_message
            or "mon nao" in normalized_message or "mon gi" in normalized_message
        ):
            result = await self._tool_executor.execute(
                tool_name="flash_sale_list", arguments={}, user_id=user_id, user_token=user_token,
            )
            if not result.success:
                return {"intent": "error", "reply": "Chưa lấy được danh sách món flash sale. Vui lòng thử lại.", "model": "live-api"}
            return {"intent": intent, "reply": self._format_tool_result("flash_sale_list", result.data), "model": "live-api"}

        if not compound and intent in {"unknown", "get_menu"} and is_high_spice_preference(message):
            result = await self._tool_executor.execute(
                tool_name="menu_lookup",
                arguments={"category": "mi-cay-han-quoc", "per_page": 20},
                user_id=user_id,
                user_token=user_token,
            )
            if not result.success:
                return {"intent": "error", "reply": "Chưa lấy được thực đơn mì cay. Vui lòng thử lại.", "model": "live-api"}
            items = self._unwrap_data(result.data)
            dishes = [item for item in items if item.get("is_available", True)] if isinstance(items, list) else []
            if not dishes:
                return {"intent": "get_menu", "reply": "Hiện chưa có món mì cay nào đang bán. Bạn có thể xem thực đơn để chọn món khác nhé.", "model": "live-api"}
            choices = []
            seen = set()
            for item in dishes:
                base_name = re.sub(r"\s+(nho|lon)$", "", normalize_diacritics(item["name"]))
                if base_name not in seen:
                    choices.append(item["name"])
                    seen.add(base_name)
                if len(choices) == 5:
                    break
            names = ", ".join(choices)
            return {
                "intent": "get_menu",
                "reply": f"Bạn thích ăn cay nhiều thì có thể thử {names}. Khi chọn mì cay, bạn có thể chọn cấp cay phù hợp, tối đa cấp 7.",
                "model": "live-api",
            }

        ingredient_answer = await self._answer_ingredient_question(message, user_id, user_token)
        if ingredient_answer is not None:
            return ingredient_answer

        live_answer = await self._answer_menu_requests(message, user_id, user_token)
        if live_answer is not None:
            return live_answer

        if not self._gemini.is_configured:
            logger.error("Gemini provider not configured")
            return {
                "intent": "error",
                "reply": "Dịch vụ AI chưa được cấu hình. Vui lòng liên hệ quản trị viên.",
                "model": self._gemini.model_name,
                "latency_ms": 0,
            }

        # Build prompt with tools
        system_prompt, tool_declarations = self._build_tool_prompt(message)
        system_prompt += "\nKhách hiện tại " + ("đã đăng nhập." if user_token else "chưa đăng nhập.")
        expanded_message = normalize_chat_text(message)
        model_message = message
        if expanded_message != normalized_message:
            model_message += "\n\n(Bản chuẩn hóa cách viết: " + expanded_message + ")"
        if write_issue in {"missing_item", "missing_quantity", "invalid_spice"}:
            system_prompt += "\nYêu cầu thêm giỏ còn thiếu món hoặc số lượng. Hãy trả lời phần tra cứu nếu có và hỏi lại thông tin thiếu; không nói rằng đã thêm món."

        # Get RAG context if enabled
        rag_context = ""
        if use_rag:
            rag_context = await self._build_rag_context(message)

        # If using RAG, combine with tool prompt
        if use_rag and rag_context:
            system_prompt = f"""{system_prompt}

THÔNG TIN THAM KHẢO TỪ CƠ SỞ DỮ LIỆU:
{rag_context}
Hãy sử dụng công cụ khi cần thông tin chính xác về giá, tồn kho, đơn hàng, giỏ hàng...
Với các thông tin chung (địa chỉ, giờ mở cửa), bạn có thể trả lời dựa trên THÔNG TIN THAM KHẢO.
"""
        # Call Gemini with function calling
        import time
        start = time.perf_counter()

        # Separate history from the current message: Gemini gets the current
        # message as its own turn, the history as prior turns.
        prior_history = messages or []
        if prior_history and prior_history[-1] == {"role": "user", "content": message}:
            prior_history = prior_history[:-1]

        result = await asyncio.to_thread(self._gemini.generate_with_functions,
            prompt=model_message,
            system_instruction=system_prompt,
            tools=tool_declarations,
            temperature=0.6,
            history=prior_history,
            function_calling_mode="ANY" if intent == "add_to_cart" and write_issue is None else "AUTO",
        )

        latency_ms = int((time.perf_counter() - start) * 1000)

        if result.error:
            logger.warning(f"Gemini function calling error: {result.error}")
            if compound:
                clauses = [clause for clause in split_chat_clauses(message) if detect_intent(clause) in intents]
                answers = await asyncio.gather(*(
                    self._read_only_fallback(clause, user_id, user_token) for clause in clauses
                ))
                replies = list(dict.fromkeys(answer["reply"] for answer in answers if answer))
                fallback = next((answer for answer in answers if answer), None)
                if fallback:
                    quick_action = next((answer["quick_action"] for answer in answers if answer and answer.get("quick_action")), None)
                    if None in answers:
                        replies.append("Mình chưa xử lý được phần còn lại. Bạn thử gửi riêng phần đó nhé.")
                    fallback = {**fallback, "reply": "\n\n".join(replies), "quick_action": quick_action}
            else:
                fallback = await self._read_only_fallback(message, user_id, user_token)
            if fallback:
                fallback["fallback_used"] = True
                return fallback
            return {
                "intent": "error",
                "reply": f"Lỗi khi xử lý yêu cầu: {result.error}",
                "model": result.model,
                "latency_ms": result.latency_ms or latency_ms,
            }

        # Process function calls
        tool_results: list[dict[str, Any]] = []
        tool_history: list[dict[str, Any]] = []
        tool_calls = result.function_calls or []
        allowed_tool_names = {tool["name"] for tool in tool_declarations}
        final_response = "" if tool_calls else (result.text or "")

        for round_idx in range(max_tool_rounds):
            if not tool_calls:
                break

            # Execute this round's tool calls
            function_responses: list[dict[str, Any]] = []
            async def execute_call(tool_call):
                tool_name = tool_call.get("name", "")
                tool_args = tool_call.get("args", {})

                if tool_name not in allowed_tool_names:
                    return ToolResult(
                        tool=tool_name, success=False,
                        error="Công cụ không có trong yêu cầu hiện tại.",
                        error_code="TOOL_NOT_OFFERED",
                    )
                if tool_name == "cart_add_item" and write_issue is not None:
                    return ToolResult(
                        tool=tool_name, success=False,
                        error="Vui lòng nêu rõ món và số lượng trước khi thêm vào giỏ.",
                        error_code="CLARIFICATION_REQUIRED",
                    )
                return await self._tool_executor.execute(
                    tool_name=tool_name, arguments=tool_args, user_id=user_id, user_token=user_token,
                )

            executions = await asyncio.gather(*(execute_call(call) for call in tool_calls))
            for tool_call, exec_result in zip(tool_calls, executions):
                tool_name = tool_call.get("name", "")
                tool_args = tool_call.get("args", {})
                tool_results.append({
                    "tool": tool_name,
                    "args": tool_args,
                    "result": exec_result.data if exec_result.success else None,
                    "error": exec_result.error if not exec_result.success else None,
                    "error_code": exec_result.error_code,
                    "latency_ms": exec_result.latency_ms,
                })

                function_responses.append({
                    "name": tool_name,
                    "response": exec_result.data if exec_result.success else {
                        "error": exec_result.error or "Tool execution failed"
                    },
                })

            # If every tool in this round was a write tool awaiting confirmation,
            # stop here — the confirmation card is shown to the customer and the
            # tool re-runs later via the Laravel pending-action flow.
            all_pending_confirmation = all(
                tr.get("error_code") == "CONFIRMATION_REQUIRED" for tr in tool_results[-len(tool_calls):]
            )
            if all_pending_confirmation:
                break

            # Feed results back so the model composes the final answer. The
            # history and the originating user turn must be replayed here too:
            # without them Gemini sees only a bare function_call/response pair
            # and loses the question it is meant to answer.
            round_start = time.perf_counter()
            tool_history.extend(GeminiProvider._build_function_contents(
                "", function_responses=function_responses, prior_function_calls=tool_calls,
            ))
            next_result = await asyncio.to_thread(self._gemini.generate_with_functions,
                prompt="",
                system_instruction=system_prompt,
                tools=tool_declarations,
                temperature=0.6,
                history=prior_history + [
                    {"role": "user", "content": model_message},
                ],
                tool_history=tool_history,
            )
            latency_ms += int((time.perf_counter() - round_start) * 1000)

            if next_result.error:
                logger.warning(f"Gemini follow-up tool round error: {next_result.error}")
                break

            if next_result.text:
                final_response = next_result.text
            tool_calls = next_result.function_calls or []

        # If there are function calls, include results in response
        if tool_results and all(tr.get("error_code") in {"TIMEOUT", "CONNECTION_ERROR", "INTERNAL_ERROR"} for tr in tool_results):
            return {"intent": "error", "reply": "Không thể lấy dữ liệu nhà hàng. Vui lòng thử lại.", "model": result.model}

        if tool_results and not final_response:
            results_summary = []
            menu_unresolved = False
            found_menu_item = False
            for tr in tool_results:
                if tr.get("error_code") == "CONFIRMATION_REQUIRED":
                    results_summary.append(self._CONFIRMATION_PROMPT)
                elif tr["tool"] == "menu_lookup":
                    items = self._unwrap_data(tr["result"])
                    items = items if isinstance(items, list) else []
                    if "add_to_cart" in intents:
                        items = [item for item in items if menu_name_key(item["name"]) in expanded_message]
                    if items:
                        found_menu_item = True
                        results_summary.append(self._format_tool_result("menu_lookup", items))
                    else:
                        menu_unresolved = True
                elif tr["result"]:
                    result_str = self._format_tool_result(tr["tool"], tr["result"])
                    if result_str:
                        results_summary.append(result_str)

            if menu_unresolved and not found_menu_item and self._CONFIRMATION_PROMPT not in results_summary:
                results_summary.insert(0, "Mình chưa tìm thấy món bạn hỏi. Bạn nhắn lại tên món trên thực đơn giúp mình nhé.")
            final_response = "\n\n".join(dict.fromkeys(results_summary)) or "Mình chưa tra được thông tin này. Bạn thử lại giúp mình nhé."

        if "make_reservation" in intents:
            intent = "make_reservation"

        return {
            "intent": intent,
            "reply": final_response,
            "model": result.model,
            "latency_ms": result.latency_ms or latency_ms,
            "input_tokens": result.input_tokens,
            "output_tokens": result.output_tokens,
            "tool_calls": tool_results,
            "confirmation_required": any(
                tr.get("error_code") == "CONFIRMATION_REQUIRED"
                for tr in tool_results
            ),
            "quick_action": self._build_quick_action(intent),
        }

    async def _answer_menu_requests(
        self, message: str, user_id: Optional[int], user_token: Optional[str],
    ) -> Optional[dict[str, Any]]:
        if is_negated_cart_request(message):
            return None

        cart_lines: list[CartLine] = []
        menu_queries: list[str] = []
        promo_tools: dict[str, dict[str, Any]] = {}
        cart_requested = False
        needs_order_details = False
        asks_for_voucher = False
        for clause in split_chat_clauses(message):
            if clause in {"shop oi", "quan oi", "chao shop", "cam on", "cam on shop"}:
                continue
            order = cart_command_body(clause)
            promo = promotion_query_tool(clause)
            name = named_menu_query(clause)
            if order is not None:
                cart_requested = True
                lines = parse_cart_lines(order)
                needs_order_details |= not lines
                cart_lines.extend(lines)
            elif promo:
                promo_tools[promo] = {"active": True} if promo == "promotion_list" else {}
                asks_for_voucher |= bool(re.search(r"\b(?:voucher|ma (?:khuyen mai|giam gia|uu dai))\b", clause))
            elif name:
                menu_queries.append(name)
            else:
                return None
        if not (cart_requested or menu_queries or promo_tools):
            return None

        names = dict.fromkeys([line.name for line in cart_lines] + menu_queries)
        calls = [("menu_lookup", {"search": name, "per_page": 50}) for name in names]
        calls.extend(promo_tools.items())
        results = await asyncio.gather(*(
            self._tool_executor.execute(tool_name=tool, arguments=args, user_id=user_id, user_token=user_token)
            for tool, args in calls
        ))
        matches: dict[str, list[dict]] = {}
        for name, result in zip(names, results):
            if not result.success:
                continue
            items = self._unwrap_data(result.data)
            if not isinstance(items, list):
                continue
            exact = [item for item in items if menu_name_key(item["name"]) == name]
            matches[name] = exact or [
                item for item in items if menu_name_key(item["name"]) in {name + " nho", name + " lon"}
            ]

        replies = []
        pending_calls = []
        if cart_requested:
            order_items = []
            order_labels = []
            size_needed = False
            if needs_order_details:
                replies.append("Bạn cho mình tên và số lượng từng món nhé.")
            for line in cart_lines:
                items = matches.get(line.name)
                if items is None:
                    replies.append("Mình chưa tra được món bạn muốn thêm. Bạn thử lại nhé.")
                elif not items:
                    replies.append("Mình chưa tìm thấy món bạn gọi. Bạn nhắn lại tên món trên thực đơn giúp mình nhé.")
                elif len(items) > 1:
                    available = [item["name"] for item in items if item["is_available"]]
                    if available:
                        size_needed = True
                        dish_name = available[0].rsplit(" ", 1)[0]
                        order_labels.append(self._describe_cart_line(line, dish_name))
                        if len(available) > 1:
                            if sum(item.name.startswith("mi cay ") for item in cart_lines) > 1:
                                replies.append(f"{CART_SIZE_PROMPT} cho {dish_name.lower()} ạ?")
                            else:
                                replies.append(f"{CART_SIZE_PROMPT} ạ?")
                        else:
                            replies.append(f"Hiện món này còn {available[0]}. {CART_SIZE_REMINDER}")
                    else:
                        replies.append(f"{items[0]['name'].rsplit(' ', 1)[0]} hiện đã hết cả hai cỡ.")
                elif not items[0]["is_available"]:
                    replies.append(f"{items[0]['name']} hiện đã hết.")
                else:
                    order_items.append((line, items[0]))
                    order_labels.append(self._describe_cart_line(line, items[0]["name"]))

            if size_needed:
                summary = " và ".join(filter(None, (", ".join(order_labels[:-1]), order_labels[-1])))
                replies[0] = f"Mình hiểu bạn muốn {summary}. {replies[0]}"
            elif not needs_order_details and len(order_items) == len(cart_lines):
                if user_token:
                    pending_calls = await self._prepare_cart(order_items, user_id, user_token)
                    replies.append(self._CONFIRMATION_PROMPT if pending_calls else "Mình chưa chuẩn bị được giỏ hàng. Bạn thử lại nhé.")
                else:
                    replies.append("Bạn đăng nhập để mình chuẩn bị giỏ hàng nhé.")

        for name in dict.fromkeys(menu_queries):
            if name in matches:
                replies.append(self._format_tool_result("menu_lookup", matches[name]))
            else:
                replies.append(f"Mình chưa tra được “{name}”. Bạn thử lại nhé.")

        combos = self._matching_cart_combos(cart_lines, matches) if promo_tools else []
        replies.extend(combos)
        for tool, result in zip(promo_tools, results[len(names):]):
            if tool == "promotion_list" and combos and not asks_for_voucher:
                continue
            if not result.success:
                replies.append("Mình chưa tra được khuyến mãi hiện tại. Bạn thử lại nhé.")
            elif tool != "promotion_list" or not combos or self._unwrap_data(result.data):
                replies.append(self._format_tool_result(tool, result.data))

        intent = "add_to_cart" if cart_requested else "get_price" if menu_queries else "get_promotion"
        return {"intent": intent, "reply": "\n\n".join(dict.fromkeys(replies)), "model": "live-api",
                "tool_calls": pending_calls, "confirmation_required": bool(pending_calls)}

    async def _prepare_cart(
        self, order_items: list[tuple[CartLine, dict]], user_id: Optional[int], user_token: str,
    ) -> list[dict]:
        args_list = []
        for line, item in order_items:
            args = {"menu_item_id": item["id"], "quantity": line.quantity}
            if line.spicy_level is not None:
                args["spicy_level"] = line.spicy_level
            args_list.append(args)
        checks = await asyncio.gather(*(
            self._tool_executor.execute(tool_name="cart_add_item", arguments=args,
                                        user_id=user_id, user_token=user_token)
            for args in args_list
        ))
        if any(check.error_code != "CONFIRMATION_REQUIRED" for check in checks):
            return []
        return [{"tool": "cart_add_item", "args": args, "error_code": check.error_code}
                for args, check in zip(args_list, checks)]

    @staticmethod
    def _describe_cart_line(line: CartLine, name: str) -> str:
        if line.name.startswith("mi cay "):
            name = "tô " + name.lower()
        elif line.name == "7-up":
            name = "lon " + name
        else:
            name = "phần " + name
        spice = f" cấp {line.spicy_level}" if line.spicy_level is not None else ""
        return f"{line.quantity} {name}{spice}"

    @staticmethod
    def _matching_cart_combos(lines: list[CartLine], matches: dict[str, list[dict]]) -> list[str]:
        available = {}
        for line in lines:
            for item in matches.get(line.name, []):
                if item["is_available"]:
                    previous = available.get(item["id"], (item, 0))[1]
                    available[item["id"]] = (item, previous + line.quantity)

        replies = []
        for item, quantity in available.values():
            for combo in item.get("suggestions", []):
                side = combo["suggested_item"]
                if not combo["saving"] or side["id"] not in available:
                    continue
                price = f"{combo['combo_price']:,}".replace(",", ".")
                saving = f"{combo['saving']:,}".replace(",", ".")
                count = min(quantity, available[side["id"]][1])
                replies.append(f"Nếu chọn {item['name']}, bạn ghép được {count} combo với {side['name']}, "
                               f"giá {price}đ mỗi combo (tiết kiệm {saving}đ).")
        return replies

    async def _recommend_non_spicy(
        self, message: str, user_id: Optional[int], user_token: Optional[str],
    ) -> dict[str, Any]:
        budget = re.search(
            r"\b(duoi|nho hon|toi da|khong qua)\s+([0-9]+(?:[.,][0-9]+)*)"
            r"\s*(k|nghin|ngan|dong|d)?\b(?![.,][0-9])",
            message,
        )
        max_price = None
        preference = "không cay"
        if budget:
            comparison, amount, unit = budget.groups()
            multiplier = 1000 if unit in {"k", "nghin", "ngan"} else 1
            if multiplier == 1000 and re.fullmatch(r"[0-9]+[.,][0-9]{1,2}", amount):
                whole, fraction = re.split(r"[.,]", amount)
                price = int(whole) * multiplier + int(fraction.ljust(3, "0"))
            else:
                price = int(re.sub(r"[.,]", "", amount)) * multiplier
            strict = comparison in {"duoi", "nho hon"}
            max_price = price - int(strict)
            formatted = f"{price:,}".replace(",", ".")
            preference += f" {'dưới' if strict else 'tối đa'} {formatted}đ"

        dishes = []
        page = 1
        while True:
            result = await self._tool_executor.execute(
                tool_name="menu_lookup",
                arguments={"spicy_level": 0, "per_page": 50, "page": page},
                user_id=user_id,
                user_token=user_token,
            )
            if not result.success:
                return {"intent": "error", "reply": "Chưa lấy được thực đơn. Vui lòng thử lại.", "model": "live-api"}

            # Use the price returned by Laravel, which includes active discounts.
            # Some legacy dishes are marked level 0 despite having spicy sauce.
            dishes.extend(
                item for item in self._unwrap_data(result.data)
                if item["is_available"] and item["spicy_level"] == 0
                and item["category_slug"] not in {"mi-cay-han-quoc", "topping-them", "do-uong"}
                and not re.search(r"\b(?:sot cay|cay cap|tokbokki pho mai)\b", normalize_diacritics(item["name"]))
                and (max_price is None or item["price"] <= max_price)
            )
            if len(dishes) >= 5 or page >= result.data.get("meta", {}).get("last_page", 1):
                break
            page += 1

        reply = f"Hiện mình chưa có món {preference} đang bán."
        if dishes:
            reply = f"Mình gợi ý bạn các món {preference} này nhé:\n{self._format_tool_result('menu_lookup', dishes)}"
        return {"intent": "get_menu", "reply": reply, "model": "live-api"}

    # ------------------------------------------------------------------
    # Quick actions
    # ------------------------------------------------------------------

    # Booking is served by a form the frontend opens, not by a model-written
    # tool call: the customer fills date/time/phone themselves, so the
    # restaurant schedule and the date format are always correct.
    _RESERVATION_QUICK_ACTION = {
        "type": "reservation_form",
        "label": "Đặt bàn",
        "title": "Đặt bàn tại K-Spicy",
    }
    _RESERVATION_FORM_REPLY = "Bạn bấm Đặt bàn để chọn ngày, giờ và gửi yêu cầu nhé."

    def _build_quick_action(self, intent: str) -> Optional[dict[str, str]]:
        """Return the UI action the frontend should offer for this intent."""
        if intent == "make_reservation":
            return dict(self._RESERVATION_QUICK_ACTION)
        return None

    async def _answer_menu_question(
        self, name: str | None, user_id: int | None, user_token: str | None,
    ) -> dict[str, Any]:
        intent = "get_menu" if name else "get_price"
        arguments = {"search": name} if name else {"category": "mi-cay-han-quoc", "sort": "price_asc"}
        phrase = re.compile(r"\b" + re.escape(normalize_chat_text(name)) + r"\b") if name else None
        page = 1
        found_sold_out = False
        while True:
            result = await self._tool_executor.execute(
                tool_name="menu_lookup", arguments={**arguments, "per_page": 50, "page": page},
                user_id=user_id, user_token=user_token,
            )
            items = self._unwrap_data(result.data)
            if not result.success or not isinstance(items, list):
                return {"intent": "error", "reply": "Mình chưa tra được thực đơn. Bạn thử lại sau nhé.", "model": "live-api"}
            matches = [item for item in items if phrase.search(normalize_chat_text(item.get("name", "")))] if phrase else items
            available = [item for item in matches if item.get("is_available", True)]
            if available:
                item = available[0] if name else min(available, key=lambda row: row["price"])
                price = f"{item['price']:,.0f}".replace(",", ".")
                reply = (f"Quán có bán {item['name']}, giá {price} đ."
                         if name else f"Mì cay đang bán rẻ nhất là {item['name']}, giá {price} đ.")
                return {"intent": intent, "reply": reply, "model": "live-api"}
            found_sold_out = found_sold_out or bool(matches)
            meta = result.data.get("meta", {}) if isinstance(result.data, dict) else {}
            if page >= meta.get("last_page", 1):
                break
            page += 1
        if not name:
            reply = "Hiện quán chưa có món mì cay nào đang bán."
        elif found_sold_out:
            reply = f"{name.capitalize()} đang tạm hết."
        else:
            reply = f"Quán không bán {name}."
            if re.match(r"bun thai\b", normalize_chat_text(name)):
                reply += await self._suggest_spicy_noodles(user_id, user_token)
        return {"intent": intent, "reply": reply, "model": "live-api"}

    _INGREDIENT_NAMES = {
        "hanh": "hành", "toi": "tỏi", "ot": "ớt", "pho mai": "phô mai", "trung": "trứng",
        "thit": "thịt", "tom": "tôm", "muc": "mực", "ga": "gà", "bo": "bò",
        "hai san": "hải sản", "xuc xich": "xúc xích", "kim chi": "kim chi", "banh gao": "bánh gạo",
    }

    async def _answer_ingredient_question(
        self, message: str, user_id: int | None, user_token: str | None,
    ) -> Optional[dict[str, Any]]:
        """Answer "món nào có X" / "thành phần món Y" from the real recipe list of each dish."""
        normalized = normalize_chat_text(message)
        match = _INGREDIENT_ASK.search(normalized)
        if not match and not re.search(r"\b(?:nguyen lieu|thanh phan)\b", normalized) and not is_ingredient_question(message):
            return None
        ingredient = (match.group("ingredient") or match.group("avoid")) if match else None
        ingredient_label = self._INGREDIENT_NAMES.get(ingredient, ingredient) if ingredient else None

        # Prefer the exact dish the customer named, otherwise scan the whole menu.
        dish_name = None
        for candidate in split_chat_clauses(message):
            named = named_menu_query(candidate)
            if named:
                dish_name = named
                break
        if not dish_name:
            dish_match = _INGREDIENT_DISH_ASK.match(normalized.strip())
            if dish_match:
                dish_name = menu_name_key(dish_match.group("dish"))
            elif match and match.group("ingredient"):
                prefix = re.sub(r"^(?:mon|toi muon hoi|hoi|xem)\s+", "", normalized[:match.start()].strip(" ?!.,"))
                if prefix and prefix not in _INGREDIENT_GENERIC_DISHES and prefix not in {"nao", "gi", "khong"}:
                    dish_name = menu_name_key(prefix)
        arguments: dict[str, Any] = {"per_page": 50}
        if dish_name:
            arguments["search"] = dish_name

        result = await self._tool_executor.execute(
            tool_name="menu_lookup", arguments=arguments, user_id=user_id, user_token=user_token,
        )
        items = self._unwrap_data(result.data)
        if not result.success or not isinstance(items, list):
            return {"intent": "ask_ingredient", "reply": "Mình chưa tra được thành phần món lúc này. Bạn thử lại sau nhé.", "model": "live-api"}
        if dish_name:
            key = menu_name_key(dish_name)
            scoped = [item for item in items if menu_name_key(item.get("name", "")) == key] or [
                item for item in items if menu_name_key(item.get("name", "")) in {key + " nho", key + " lon"}
            ]
            if not scoped:
                return {"intent": "ask_ingredient", "reply": f"Mình chưa tìm thấy món {dish_name} trên thực đơn. Bạn nhắn lại tên món giúp mình nhé.", "model": "live-api"}
            items = scoped

        if ingredient:
            contains = []
            for item in items:
                names = [normalize_chat_text(str(i.get("name", ""))) for i in (item.get("ingredients") or []) if isinstance(i, dict)]
                if any(ingredient in name for name in names):
                    contains.append(item["name"])
            if dish_name and not contains:
                return {"intent": "ask_ingredient", "reply": f"Món {items[0]['name'] if items else dish_name} không có {ingredient_label} trong công thức.", "model": "live-api"}
            unique = list(dict.fromkeys(re.sub(r"\s+(nho|lon)$", "", name) for name in contains))
            if unique:
                avoid = bool(match and match.group("avoid"))
                if dish_name:
                    reply = f"Các món {re.sub(r'\s+(nho|lon)$', '', dish_name)} có {ingredient_label}: " + ", ".join(unique[:8]) + "."
                elif avoid:
                    reply = f"Bạn nên tránh các món có {ingredient_label}: " + ", ".join(unique[:8]) + "."
                else:
                    reply = f"Các món có {ingredient_label}: " + ", ".join(unique[:8]) + "."
                return {"intent": "ask_ingredient", "reply": reply, "model": "live-api"}
            return {
                "intent": "ask_ingredient",
                "reply": f"Hiện không có món nào dùng {ingredient_label} trong công thức. Bạn thử hỏi nguyên liệu khác nhé.",
                "model": "live-api",
            }

        item = items[0] if items else None
        if not item:
            return {"intent": "ask_ingredient", "reply": "Mình chưa tìm thấy món bạn nhắc tới. Bạn cho mình tên món nhé.", "model": "live-api"}
        summary = _ingredient_summary(item.get("ingredients"))
        reply = (f"{item['name']} gồm: {summary}." if summary
                 else f"Mình chưa có dữ liệu thành phần cho {item['name']}.")
        return {"intent": "ask_ingredient", "reply": reply, "model": "live-api"}

    async def _suggest_spicy_noodles(self, user_id: int | None, user_token: str | None) -> str:
        result = await self._tool_executor.execute(
            tool_name="menu_lookup",
            arguments={"category": "mi-cay-han-quoc", "sort": "price_asc", "per_page": 50},
            user_id=user_id,
            user_token=user_token,
        )
        items = self._unwrap_data(result.data)
        if not result.success or not isinstance(items, list):
            return ""

        available = [item for item in items if item.get("is_available")]
        seafood = re.compile(r"\b(?:hai san|tom|muc|bach tuoc)\b")
        available.sort(key=lambda item: not seafood.search(normalize_chat_text(item["name"])))
        choices = []
        names = set()
        for item in available:
            base_name = re.sub(r"\s+(nho|lon)$", "", normalize_chat_text(item["name"]))
            if base_name in names:
                continue
            names.add(base_name)
            price = f"{item['price']:,.0f}".replace(",", ".")
            choices.append(f"- {item['name']}, {price} đ")
            if len(choices) == 3:
                break
        if not choices:
            return ""
        return "\n\nNếu bạn thích món nước vị cay, mình gợi ý:\n" + "\n".join(choices)

    async def _read_only_fallback(self, message: str, user_id: Optional[int], user_token: Optional[str]) -> Optional[dict]:
        """Serve simple factual questions from live APIs when Gemini is unavailable.

        Never infer arguments for a write operation or claim it was performed.
        """
        intent = detect_intent(message)
        normalized = normalize_diacritics(message)
        if intent in {"get_cart", "add_to_cart", "track_order"} and not user_token:
            return {"intent": intent, "reply": "Bạn vui lòng đăng nhập để sử dụng chức năng này nhé.", "model": "live-api"}
        tool = {
            "get_menu": "menu_lookup", "get_price": "menu_lookup", "get_promotion": "promotion_list",
            "get_cart": "cart_view", "track_order": "order_list",
            "make_reservation": "reservation_options", "reservation_info": "reservation_options",
        }.get(intent)
        prefix = ""
        if intent == "make_reservation":
            prefix = self._RESERVATION_FORM_REPLY + "\n"
        if not tool:
            return None
        arguments = {}
        if tool == "menu_lookup":
            arguments["per_page"] = 50
        elif tool == "promotion_list":
            arguments["active"] = True
        result = await self._tool_executor.execute(tool_name=tool, arguments=arguments, user_id=user_id, user_token=user_token)
        if not result.success:
            return None
        data = result.data
        if tool == "menu_lookup":
            items = self._unwrap_data(data)
            if isinstance(items, list):
                exact = [item for item in items if normalize_diacritics(item.get("name", "")) in normalized]
                if exact:
                    data = exact
                elif intent == "get_price":
                    return {"intent": intent, "reply": "Bạn cho mình tên món muốn xem giá nhé.", "model": "live-api"}
                elif "mi cay" in normalized:
                    data = [item for item in items if "mi cay" in normalize_diacritics(item.get("name", ""))]
        reply = self._format_tool_result(tool, data)
        if not reply:
            return None
        return {
            "intent": intent,
            "reply": prefix + reply,
            "model": "live-api",
            "quick_action": self._build_quick_action(intent),
        }

    @staticmethod
    def _unwrap_data(result: Any) -> Any:
        """
        Unwrap the Laravel envelope so formatters see the payload itself.

        Laravel controllers answer with {"success": bool, "message": str, "data": ...}
        but the shape of `data` differs per endpoint (list for menu, dict for
        a single item, nested dict for cart). Normalize to the `data` payload
        when present, otherwise return the result untouched.
        """
        if isinstance(result, dict) and "data" in result:
            return result["data"]
        return result

    def _format_tool_result(self, tool_name: str, result: Any) -> str:
        """Format tool result for display."""
        if result is None:
            return ""

        payload = self._unwrap_data(result)

        if tool_name == "flash_sale_list":
            items = payload if isinstance(payload, list) else []
            if not items:
                return "Hiện chưa có món nào đang flash sale."
            lines = ["Các món đang flash sale:"]
            for item in items[:10]:
                sale = item.get("flash_sale") or {}
                price = f"{sale.get('price', 0):,.0f}".replace(",", ".")
                original = f"{sale.get('original_price', 0):,.0f}".replace(",", ".")
                lines.append(f"- {item.get('name', 'Món ăn')}: {price}đ (giá gốc {original}đ)")
            return "\n".join(lines)

        # Menu lookup — Laravel returns a LIST of items for GET /api/menu
        if tool_name == "menu_lookup":
            items = payload if isinstance(payload, list) else payload.get("items", [])
            if items:
                lines = []
                for item in items[:5]:  # Limit to 5 items
                    name = item.get("name", "N/A")
                    price = item.get("price_formatted", f"{item.get('price', 0):,.0f} đ")
                    spicy = item.get("spicy_level", 0)
                    spicy_str = "🌶" * spicy if spicy else ""
                    avail = item.get("is_available")
                    avail_str = "" if avail is None else (" (còn)" if avail else " (hết)")
                    lines.append(f"- {name} {spicy_str}: {price}{avail_str}")
                    ingredient_str = _ingredient_summary(item.get("ingredients"))
                    if ingredient_str:
                        lines.append(f"  Thành phần: {ingredient_str}")
                return "\n".join(lines)
            return "Không có món nào phù hợp."

        # Menu item detail
        if tool_name == "menu_item_detail":
            data = payload if isinstance(payload, dict) else {}
            name = data.get("name", "N/A")
            price = data.get("price_formatted", f"{data.get('price', 0):,.0f} đ")
            desc = data.get("description", "")
            spicy = data.get("spicy_level", 0)
            spicy_str = "🌶" * spicy if spicy else "Không cay"
            available = data.get("is_available", True)
            avail_str = "Còn" if available else "Hết"
            ingredients = data.get("ingredients") or []
            ingredient_str = _ingredient_summary(ingredients)
            lines = [name, f"Giá: {price}", f"Cấp cay: {spicy_str}", f"Trạng thái: {avail_str}"]
            if ingredient_str:
                lines.append(f"Thành phần: {ingredient_str}")
            if desc:
                lines.append(desc)
            return "\n".join(lines)

        # Cart view
        if tool_name == "cart_view":
            data = payload if isinstance(payload, dict) else {}
            items = data.get("items", [])
            subtotal = data.get("subtotal_formatted", f"{data.get('subtotal', 0):,.0f} đ")
            if items:
                lines = ["Giỏ hàng của bạn:"]
                for item in items:
                    menu_item = item.get("menu_item", {})
                    name = menu_item.get("name", item.get("name", "N/A"))
                    qty = item.get("quantity", 1)
                    price = item.get("subtotal_formatted", f"{item.get('subtotal', 0):,.0f} đ")
                    lines.append(f"- {name} x{qty}: {price}")
                lines.append(f"Tổng: {subtotal}")
                return "\n".join(lines)
            return "Giỏ hàng trống."

        # Order list
        if tool_name == "order_list":
            data = payload
            if isinstance(data, dict):
                data = data.get("orders", data.get("items", []))
            if data:
                lines = ["Đơn hàng của bạn:"]
                for order in data[:5]:  # Limit to 5
                    code = order.get("code", "N/A")
                    status = order.get("status", "N/A")
                    total = order.get("total_amount", 0)
                    date = order.get("placed_at", "")[:10]
                    lines.append(f"- {code} | {date} | {status} | {total:,.0f} đ")
                return "\n".join(lines)
            return "Bạn chưa có đơn hàng nào."

        # Order detail
        if tool_name == "order_detail":
            data = payload if isinstance(payload, dict) else {}
            code = data.get("code", "N/A")
            status = data.get("status", "N/A")
            total = data.get("total_amount", 0)
            items = data.get("items", [])
            lines = [f"Đơn {code} - Status: {status}"]
            lines.append(f"Tổng: {total:,.0f} đ")
            if items:
                lines.append("Món:")
                for item in items:
                    name = item.get("name", "N/A")
                    qty = item.get("quantity", 1)
                    lines.append(f"- {name} x{qty}")
            return "\n".join(lines)

        # Reservation options — GET /api/reservations/options returns the
        # reservations config (opens_at, closes_at, max_guests, min_advance,
        # timezone) plus server_now. It has no `time_slots`/`locations` keys;
        # reading those returned an empty string, so the bot told customers it
        # knew nothing about booking hours.
        if tool_name == "reservation_options":
            data = payload if isinstance(payload, dict) else {}

            def _fmt(value, fallback: str = "") -> str:
                if isinstance(value, str) and ":" in value:
                    return value[:5]
                return fallback

            opens = _fmt(data.get("opens_at"), "?")
            closes = _fmt(data.get("closes_at"), "?")
            lines = []
            if opens != "?" or closes != "?":
                lines.append(f"Giờ mở cửa: {opens} - {closes}")
            max_guests = data.get("max_guests")
            if max_guests:
                lines.append(f"Số khách tối đa mỗi lượt: {max_guests}")
            advance = data.get("min_advance_minutes")
            if advance:
                lines.append(f"Cần đặt trước tối thiểu: {advance} phút")
            lines.append("Khu vực đặt bàn: Tầng 1, Tầng 2")

            if len(lines) == 1:
                return "Chưa có thông tin khung giờ đặt bàn."
            return "\n".join(lines)

        # Category list
        if tool_name == "category_list":
            data = payload
            if isinstance(data, dict):
                data = data.get("categories", [])
            if data:
                cats = [c.get("name", "N/A") for c in data]
                return f"Danh mục: {', '.join(cats)}"
            return "Không có danh mục."

        # Promotion list
        if tool_name == "promotion_list":
            data = payload
            if isinstance(data, dict):
                data = data.get("vouchers", data.get("items", []))
            vouchers = data if isinstance(data, list) else []
            if vouchers:
                lines = ["Khuyến mãi hiện có:"]
                for v in vouchers[:3]:
                    code = v.get("code", "")
                    desc = v.get("description", "")
                    lines.append(f"- {code}: {desc}")
                return "\n".join(lines)
            return "Hiện không có khuyến mãi nào."

        # Generic fallback
        return str(payload)[:500]

    async def _build_rag_context(self, query: str) -> str:
        """Build RAG context from knowledge base."""
        if not self._tool_executor._retriever:
            try:
                self._tool_executor._retriever = create_retriever(top_k=3)
            except Exception:
                return ""

        try:
            results = await self._tool_executor._retriever.retrieve(query, top_k=3)
            if not results:
                return ""

            context_parts = []
            for i, result in enumerate(results, 1):
                chunk = result.chunk
                context_parts.append(f"[{i}] {chunk.text}")

            return "\n\n".join(context_parts)
        except Exception as e:
            logger.warning(f"Error building RAG context: {e}")
            return ""


# Singleton instances
_chat_service: Optional[ChatService] = None
_business_tool_service: Optional[BusinessToolService] = None


def get_chat_service() -> ChatService:
    """Get or create chat service singleton."""
    global _chat_service
    if _chat_service is None:
        _chat_service = ChatService()
    return _chat_service


def get_business_tool_service() -> BusinessToolService:
    """Get or create business tool service singleton."""
    global _business_tool_service
    if _business_tool_service is None:
        _business_tool_service = BusinessToolService()
    return _business_tool_service


# Convenience aliases
chat_service = get_chat_service()
business_tool_service = get_business_tool_service()
