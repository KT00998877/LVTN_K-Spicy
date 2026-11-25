"""
Chat API endpoints.
"""
from __future__ import annotations

import asyncio
import re
import time
import uuid
from datetime import datetime

from fastapi import APIRouter, HTTPException, status

from api.dependencies import InternalToken
from core import config
from core.chat_metrics import chat_metrics
from core.intent_classifier import IntentType, get_intent_classifier
from core.gemini_provider import request_deadline as gemini_request_deadline
from loguru import logger
from schemas import (
    ChatRequest,
    ChatResponse,
    ErrorResponse,
    StructuredChatRequest,
    StructuredChatResponse,
)
from services.chat_service import chat_service, business_tool_service, detect_intents, is_negated_cart_request
from services.chat_request import named_menu_query, promotion_query_tool, resume_cart_size, split_chat_clauses
from services.reservation_prefill import extract_reservation_hints

router = APIRouter(prefix="/chat", tags=["Chat"])


@router.get("/metrics")
async def chat_metrics_snapshot(_token: InternalToken) -> dict:
    """Return content-free counters to the authenticated internal caller."""
    return chat_metrics.snapshot()


# System prompt for restaurant chatbot
SYSTEM_PROMPT = """Bạn là trợ lý ảo của nhà hàng Mì Cay Hàn Quốc K-Spicy.

Bạn giúp khách hàng:
- Tìm món, xem giá, mô tả món ăn
- Giới thiệu các món nổi bật, món bán chạy
- Trả lời về giờ mở cửa, địa chỉ, thông tin liên hệ
- Tư vấn về cấp độ cay phù hợp

Nguyên tắc:
1. Trả lời bằng tiếng Việt, giọng thân thiện, xưng 'mình' - 'bạn'
2. Không bịa thông tin về giá, địa chỉ, giờ mở cửa nếu không biết
3. Nếu cần thông tin chính xác từ nhà hàng (giá, món, khuyến mãi), nói rõ rằng bạn sẽ kiểm tra và phản hồi
4. Không thực hiện đặt món, đặt bàn, thanh toán - những thao tác này cần xác thực qua hệ thống nhà hàng
5. Không spam emoji, không dùng tiếng Anh trừ tên sản phẩm

Nếu khách hỏi thông tin cần xác minh (giá, địa chỉ chính xác, khuyến mãi hiện tại), 
hãy nói: "Mình chưa thể xác minh thông tin này. Bạn có thể liên hệ trực tiếp với nhà hàng qua hotline để được hỗ trợ chính xác nhất."."""


@router.post(
    "",
    response_model=ChatResponse,
    responses={
        401: {"model": ErrorResponse, "description": "Authentication error"},
        422: {"model": ErrorResponse, "description": "Validation error"},
        503: {"model": ErrorResponse, "description": "Service unavailable"},
    },
    summary="Chat",
    description="Send a chat message and get AI response.",
)
async def chat(
    request: ChatRequest,
    _token: InternalToken,
) -> ChatResponse:
    """
    Process a chat message and return AI response.
    
    Protected by internal token authentication.
    Does not execute business tools or RAG in Phase C1.
    """
    # Generate request_id if not provided
    request_id = request.request_id or str(uuid.uuid4())
    started = time.perf_counter()

    try:
        async with asyncio.timeout(config.settings.chat_timeout_seconds):
            # The provider runs in a worker thread, so the deadline is handed
            # over explicitly: the failover chain uses it to split the budget
            # between the models it tries.
            with gemini_request_deadline(config.settings.chat_timeout_seconds):
                result = await _process_chat(request)
        if result.get("intent") == "make_reservation" and (result.get("quick_action") or {}).get("type") == "reservation_form":
            try:
                hints = await asyncio.wait_for(extract_reservation_hints(request.message), timeout=3)
                if hints:
                    result["quick_action"] = {**result["quick_action"], "prefill": hints}
            except Exception:
                pass
        if result.get("intent") == "error" or not result.get("reply", "").strip():
            chat_metrics.record(result, (time.perf_counter() - started) * 1000)
            raise HTTPException(503, detail={"code": "AI_UNAVAILABLE", "message": "Dịch vụ trả lời đang bận. Vui lòng thử lại."})

        elapsed_ms = (time.perf_counter() - started) * 1000
        result.setdefault("latency_ms", int(elapsed_ms))
        chat_metrics.record(result, elapsed_ms)

        return ChatResponse(
            request_id=request_id,
            session_id=request.session_id,
            intent=result.get("intent", "unknown"),
            reply=re.sub(r"(?i)(?:mục\s+)?/dat-?ban\b", "mục Đặt bàn", result.get("reply", "")),
            provider="gemini",
            model=result.get("model", "gemini-2.5-flash"),
            latency_ms=result.get("latency_ms", 0),
            retrieval=result.get("retrieval"),
            citations=result.get("citations"),
            tool_calls=result.get("tool_calls"),
            confirmation_required=result.get("confirmation_required", False),
            quick_action=result.get("quick_action"),
            timestamp=datetime.utcnow(),
        )

    except TimeoutError:
        chat_metrics.record_http_error(504, (time.perf_counter() - started) * 1000)
        raise HTTPException(504, detail={"code": "AI_TIMEOUT", "message": "Trợ lý phản hồi quá lâu. Vui lòng thử lại."})
    except HTTPException:
        chat_metrics.record_http_error(503)
        raise
    except Exception as e:
        chat_metrics.record_http_error(503, (time.perf_counter() - started) * 1000)
        logger.error("Chat failed request_id={} type={}", request_id, type(e).__name__)
        raise HTTPException(503, detail={"code": "AI_UNAVAILABLE", "message": "Dịch vụ trả lời tạm thời gián đoạn. Vui lòng thử lại."})


async def _process_chat(request: ChatRequest) -> dict:
    # Pass conversation history for multi-turn support
    history = [msg.model_dump() for msg in request.messages] if request.messages else None
    message = request.message
    if request.use_tools and is_negated_cart_request(request.message):
        result = {
            "intent": "unknown",
            "reply": "Mình sẽ không thêm món nào vào giỏ. Bạn có thể xem thực đơn hoặc hỏi giá món nhé.",
            "model": "live-api",
            "latency_ms": 0,
        }
        read_requests = [clause for clause in split_chat_clauses(message)
                         if promotion_query_tool(clause) or named_menu_query(clause)]
        if read_requests:
            reads = await business_tool_service.process_with_tools(
                message=", ".join(read_requests), user_id=request.user_id, user_token=request.user_token,
            )
            result = {**reads, "reply": "Mình sẽ không thêm món nào vào giỏ.\n\n" + reads["reply"]}
        return result
    if request.use_tools and history:
        prior = history[:-1] if history[-1]["role"] == "user" and history[-1]["content"] == message else history
        message = resume_cart_size(message, prior)
    intents = detect_intents(message)
    route_to_rag = intents == ["get_info"]

    if request.use_tools and not intents:
        decision = await get_intent_classifier().classify(request.message)
        if decision.intent == IntentType.BUSINESS_WRITE or decision.needs_clarification or (
            decision.intent == IntentType.BUSINESS_READ and decision.confidence < 0.75
        ):
            return {
                "intent": "unknown",
                "reply": "Bạn muốn xem thông tin hay thêm món vào giỏ? Nếu muốn thêm món, hãy cho mình tên món và số lượng nhé.",
                "model": "intent-router",
                "latency_ms": 0,
            }
        route_to_rag = decision.route == "rag"

    if request.use_tools and not route_to_rag:
        # Tool-calling path: the model can reach live Laravel data
        # (menu availability, cart, orders, reservations).
        result = await business_tool_service.process_with_tools(
            message=message,
            user_id=request.user_id,
            user_token=request.user_token,
            session_id=request.session_id,
            use_rag="get_info" in intents,
            messages=history,
        )
    else:
        # RAG-only path (default): cheaper and enough for FAQ / static info.
        result = await chat_service.process_message(
            session_id=request.session_id,
            message=request.message,
            system_prompt=None,  # Use RAG system prompt
            use_rag=True,
            messages=history,
        )
    return result



@router.post(
    "/structured",
    response_model=StructuredChatResponse,
    responses={
        401: {"model": ErrorResponse, "description": "Authentication error"},
        422: {"model": ErrorResponse, "description": "Validation error"},
        503: {"model": ErrorResponse, "description": "Service unavailable"},
    },
    summary="Chat Structured (Development Only)",
    description="Test structured JSON output from Gemini. Not for production.",
)
async def chat_structured(
    request: StructuredChatRequest,
    _token: InternalToken,
) -> StructuredChatResponse:
    """
    Process chat with structured JSON output.
    
    DEVELOPMENT ONLY - Not for production use.
    Tests Gemini's structured output capability.
    """
    request_id = request.request_id or str(uuid.uuid4())

    try:
        result = await asyncio.wait_for(chat_service.process_structured(
            session_id=request.session_id,
            message=request.message,
            system_prompt=SYSTEM_PROMPT,
        ), timeout=config.settings.chat_timeout_seconds)

        return StructuredChatResponse(
            request_id=request_id,
            session_id=request.session_id,
            intent=result.get("intent", "unknown"),
            reply=result.get("reply", ""),
            confidence=result.get("confidence", 0.0),
            model=result.get("model", "gemini-2.5-flash"),
            latency_ms=result.get("latency_ms", 0),
            timestamp=datetime.utcnow(),
        )

    except Exception as e:
        raise HTTPException(
            status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
            detail={
                "code": "GEMINI_ERROR",
                "message": "Dịch vụ trả lời tạm thời gián đoạn. Vui lòng thử lại.",
            },
        )
