"""Interpret common Vietnamese chat shorthand and explicit menu requests."""
from __future__ import annotations

import re
import unicodedata
from dataclasses import dataclass


def normalize_diacritics(text: str) -> str:
    decomposed = unicodedata.normalize("NFD", text.lower())
    return "".join(ch for ch in decomposed if not unicodedata.combining(ch)).replace("đ", "d")


_ALIASES = {
    "mk": "minh", "mik": "minh", "mjk": "minh",
    "ko": "khong", "hok": "khong", "khum": "khong",
    "km": "khuyen mai", "kmai": "khuyen mai", "bn": "bao nhieu", "bnh": "bao nhieu",
    "btuoc": "bach tuoc", "bachtuoc": "bach tuoc", "b tuoc": "bach tuoc", "b.tuoc": "bach tuoc",
    "7up": "7-up", "7 up": "7-up",
}
_ALIAS_PATTERN = re.compile(r"\b(?:(?<!\d )km|" + "|".join(re.escape(word) for word in _ALIASES if word != "km") + r")\b")
_POLITENESS = r"(?:\s+(?:nha|nhe|voi|di|a|vay|thoi))+$"
CART_SIZE_PROMPT = "Bạn chọn tô nhỏ hay tô lớn"
CART_SIZE_REMINDER = "Bạn nhắn cỡ tô muốn chọn giúp mình nhé."
CART_QUANTITY_PROMPT = "Bạn muốn thêm bao nhiêu phần?"
CART_ITEM_PROMPT = "Bạn muốn thêm món nào?"
CART_NOODLE_PROMPT = "Bạn muốn chọn loại mì cay nào?"
CART_SPICE_PROMPT = "Bạn chọn cấp cay từ 0 đến 7 nhé."
_CART_PREFIX = re.compile(
    r"^(?:(?:shop|quan)(?:\s+oi)?\s+)?"
    r"(?:(?:(?:minh|toi|em)\s+(?:muon\s+)?)?them(?:\s+(?:cho\s+)?minh)?|cho\s+(?:minh|toi|em|anh|chi)|"
    r"(?:minh|toi|em)\s+(?:muon\s+)?(?:goi|dat|mua))\s+"
)
_DISH_UNITS = r"to|phan|suat|mon|cai|lon|ly|chai"
_FOOD_ORDER_PREFIX = re.compile(
    r"^(?:(?:minh|toi|em)\s+(?:muon\s+)?)?(?:goi|dat|mua)"
    r"(?:\s+(?:giup|ho)\s+(?:minh|toi|em))?\s+"
)
_FOOD_ORDER_ITEM = re.compile(
    r"^(?:\d+\s+)?(?:(?:" + _DISH_UNITS + r")\s+)?"
    r"(?:mi(?:\s+cay)?|combo|tra|nuoc|7-up|com|ga(?: ran)?|khoai tay|xuc xich)\b"
)
_NOODLE_TYPE = re.compile(
    r"(?:ga|bo|hai san|tom|muc|bach tuoc|cha ca|xuc xich|thap cam)(?:\s+(?:nho|lon))?"
)
_SPICE_OPTION = r"(?:cap(?: do)?(?: cay)?|do(?: cay)?)\s*(\d+)\b|(\d+)\s*do(?: cay)?\b"
_UNSPECIFIED_ITEMS = {"", "vao", "mi", "mi cay", "mon", "mon nay", "mon do", "nay", "no", "do", "topping"}
_MENU_FOLLOWUP = re.compile(
    r"(?:(?:mon (?:nay|do)|no)\s+)?(gia bao nhieu|bao nhieu tien|bao nhieu|con(?: hang)? khong)"
)


def normalize_chat_text(text: str) -> str:
    text = re.sub(r"\bgiỏ\b(?!\s+hàng)", "giỏ hàng", text, flags=re.IGNORECASE)
    normalized = re.sub(r"[^\S\n]+", " ", normalize_diacritics(text)).strip()
    normalized = re.sub(r"\b(\d{1,2})(?=(?:to|phan|suat|mon|cai|lon|ly|chai)\b)", r"\1 ", normalized)
    normalized = re.sub(r"\bcap(?=\d+\b)", "cap ", normalized)
    return _ALIAS_PATTERN.sub(lambda match: _ALIASES[match[0]], normalized)


def split_chat_clauses(message: str) -> list[str]:
    # Keep decimal separators and quantity-led continuations in the same clause.
    return [part.strip() for part in re.split(
        r"[;?!\n]+|\.(?!\d)|,(?!\s*(?:(?:voi|va|cung)\s+)?\d+\s|\d)|\bva\b(?!\s+\d+\s)|\b(?:roi|sau do)\b|"
        r"\bvoi\b(?=\s+(?:co|hoi|xem|gia|khuyen mai)\b)",
        normalize_chat_text(message),
    ) if part.strip()]


def cart_command_body(clause: str) -> str | None:
    clause = re.sub(_POLITENESS, "", clause.rstrip("?!., "))
    prefix = _CART_PREFIX.match(clause)
    if prefix:
        body = clause[prefix.end():]
        is_reservation = re.match(r"^(?:\d+\s+)?(?:ban|cho)\b", body)
        if not is_reservation and (re.match(r"[0-9]+\s", body) or re.search(r"\bgio(?: hang)?$", body)):
            return re.sub(r"(?:^|\s)(?:vao\s+)?gio(?: hang)?$", "", body).strip()
    if order := _FOOD_ORDER_PREFIX.match(clause):
        body = clause[order.end():]
        asks_question = re.search(
            r"\b(?:bao nhieu(?: tien)?|o dau|nhu the nao|(?:con(?: hang)?|duoc) khong|"
            r"(?:gi|nao)(?:\s+(?:nhi|vay|ngon))?)$",
            body,
        )
        if _FOOD_ORDER_ITEM.match(body) and not asks_question:
            return re.sub(r"\s+(?:vao\s+)?gio(?: hang)?$", "", body)
    return None


def menu_name_key(name: str) -> str:
    name = normalize_chat_text(name)
    name = re.sub(r"\b(mi(?: cay)?) bt\b", r"\1 bach tuoc", name)
    name = re.sub(r"^mi (?=(?:bo|ga|cha ca|hai san|tom|muc|bach tuoc|xuc xich|thap cam)\b)", "mi cay ", name)
    name = re.sub(r"\s+(?:size|co)\s+(?=nho\b|lon\b)", " ", name)
    return name


def named_menu_query(clause: str) -> str | None:
    clause = re.sub(_POLITENESS, "", clause)
    if order := _FOOD_ORDER_PREFIX.match(clause):
        body = clause[order.end():]
        if _FOOD_ORDER_ITEM.match(body):
            clause = body
    match = re.fullmatch(
        r"(?:(?:cho minh hoi|hoi|xem)\s+)?(?:gia\s+(.+?)(?:\s+(?:la\s+)?bao nhieu(?: tien)?)?|"
        r"(.+?)\s+(?:(?:gia\s+)?bao nhieu(?: tien)?|con(?: hang)? khong))",
        clause,
    )
    if match:
        name = menu_name_key(match[1] or match[2])
        if name not in {"bao nhieu", "mi cay", "mon", "mon nay", "mon do", "nay", "no"} and not re.search(
            r"\b(?:mon nao|mon gi|khong cay|duoi|toi da|nho hon|khong qua)\b", name,
        ):
            return name
    return None


def promotion_query_tool(clause: str) -> str | None:
    clause = re.sub(_POLITENESS, "", clause)
    if re.fullmatch(
        r"(?:(?:cho minh hoi|cho minh xem|hom nay|bay gio|hien|dang|co|xem|cac|ma|mon nao|mon gi)\s+)*"
        r"(?:khuyen mai|uu dai|giam gia|voucher|flash[ -]?sale)"
        r"(?:\s+(?:gi|nao|khong|hien co|hom nay|bay gio|con hieu luc))*",
        clause,
    ):
        return "flash_sale_list" if re.search(r"flash[ -]?sale|\bmon (?:nao|gi)\b", clause) else "promotion_list"
    return None


@dataclass(frozen=True)
class CartLine:
    name: str
    quantity: int
    spicy_level: int | None


@dataclass(frozen=True)
class CartDraft:
    name: str
    quantity: int | None
    spicy_level: int | None

    @property
    def needs_item(self) -> bool:
        return self.name in _UNSPECIFIED_ITEMS

    def as_command(self) -> str:
        parts = ["them"]
        if self.quantity is not None:
            parts.append(str(self.quantity))
        if self.name:
            parts.append(self.name)
        if self.spicy_level is not None:
            parts.append(f"cap {self.spicy_level}")
        return " ".join(parts + ["vao gio hang"])


def _cart_draft(body: str) -> CartDraft:
    spice = re.search(r"(?<!\S)(?:" + _SPICE_OPTION + r")", body)
    spicy_level = int(spice[1] or spice[2]) if spice else None
    if spice:
        body = f"{body[:spice.start()]} {body[spice.end():]}".strip()
    amount = re.match(r"^(\d+)(?:\s+(?:" + _DISH_UNITS + r")\b)?(?:\s+|$)", body)
    quantity = int(amount[1]) if amount else None
    name = body[amount.end():] if amount else body
    name = menu_name_key(re.sub(r"^mon\s+", "", name.strip()))
    if name in _UNSPECIFIED_ITEMS and name != "mi cay":
        name = ""
    return CartDraft(name, quantity, spicy_level)


def single_cart_draft(message: str) -> CartDraft | None:
    clauses = split_chat_clauses(message)
    if len(clauses) != 1:
        return None
    body = cart_command_body(clauses[0])
    if body is None or re.search(r"\b(?:va|voi|cung)\s+\d|[,;+]", body):
        return None
    return _cart_draft(body)


def parse_cart_lines(body: str) -> list[CartLine]:
    lines = []
    for part in re.split(r"\s*(?:,\s*(?:(?:voi|va|cung)\s+)?|\+|\b(?:voi|va|cung)\b)\s*(?=[0-9]+\s)", body):
        draft = _cart_draft(re.sub(_POLITENESS, "", part))
        if draft.needs_item or draft.quantity is None or not 1 <= draft.quantity <= 99:
            return []
        if draft.spicy_level is not None and (draft.spicy_level > 7 or not draft.name.startswith("mi cay ")):
            return []
        lines.append(CartLine(draft.name, draft.quantity, draft.spicy_level))
    return lines


def _apply_cart_followup(draft: CartDraft, message: str) -> CartDraft | None:
    choice = re.sub(_POLITENESS, "", normalize_chat_text(message).rstrip(".!?"))
    choice = re.sub(r"^(?:cho minh|cho toi|lay|chon)\s+", "", choice)
    if spice := re.fullmatch(_SPICE_OPTION, choice):
        return CartDraft(draft.name, draft.quantity, int(spice[1] or spice[2]))
    if choice == "khong cay":
        return CartDraft(draft.name, draft.quantity, 0)
    if amount := re.fullmatch(
        r"(\d+)(?:\s+(" + _DISH_UNITS + r"))?(?:\s+(?:" + _SPICE_OPTION + r"))?", choice,
    ):
        spice = amount[3] or amount[4]
        if amount[2] or spice or draft.quantity is None or not 1 <= draft.quantity <= 99:
            return CartDraft(
                draft.name, int(amount[1]), int(spice) if spice is not None else draft.spicy_level,
            )
    if size := re.fullmatch(r"(?:(?:to|phan|size|co)\s+)*(nho|lon)", choice):
        if draft.name.startswith("mi cay "):
            name = re.sub(r"\s+(?:nho|lon)$", "", draft.name)
            return CartDraft(f"{name} {size[1]}", draft.quantity, draft.spicy_level)
    if draft.name == "mi cay" and _NOODLE_TYPE.fullmatch(choice):
        return CartDraft(f"mi cay {choice}", draft.quantity, draft.spicy_level)
    if draft.needs_item and re.fullmatch(r"(?:mon |mi (?:cay )?)[\w -]+", choice):
        item = _cart_draft(choice)
        if not item.needs_item:
            spice = item.spicy_level if item.spicy_level is not None else draft.spicy_level
            return CartDraft(item.name, draft.quantity, spice)
    return None


def active_cart_draft(history: list[dict]) -> CartDraft | None:
    """Recover a draft only from consecutive clarification turns in this session."""
    prompts = (
        CART_QUANTITY_PROMPT, CART_ITEM_PROMPT, CART_NOODLE_PROMPT, CART_SPICE_PROMPT, CART_SIZE_PROMPT,
        CART_SIZE_REMINDER, "Bạn muốn thêm món nào và bao nhiêu phần?",
        "Bạn muốn xem thông tin hay thêm món vào giỏ? Nếu muốn thêm món, hãy cho mình tên món và số lượng nhé.",
    )
    followups = []
    for index in range(len(history) - 2, -1, -2):
        previous, reply = history[index:index + 2]
        if previous["role"] != "user" or reply["role"] != "assistant":
            return None
        if not any(prompt in reply["content"] for prompt in prompts):
            return None
        draft = single_cart_draft(previous["content"])
        if draft is not None:
            for followup in reversed(followups):
                draft = _apply_cart_followup(draft, followup)
                if draft is None:
                    return None
            return draft
        followups.append(previous["content"])
    return None


def resume_cart_details(message: str, draft: CartDraft | None) -> str:
    if draft is not None:
        updated = _apply_cart_followup(draft, message)
        if updated is not None:
            return updated.as_command()
    return message


def resume_menu_question(message: str, history: list[dict]) -> str:
    query = re.sub(_POLITENESS, "", normalize_chat_text(message).rstrip(".!?"))
    followup = _MENU_FOLLOWUP.fullmatch(query)
    if not followup:
        return message
    for index in range(len(history) - 2, -1, -2):
        previous, reply = history[index:index + 2]
        if previous["role"] != "user" or reply["role"] != "assistant":
            break
        clauses = split_chat_clauses(previous["content"])
        if len(clauses) != 1:
            break
        clause = re.sub(_POLITENESS, "", clauses[0])
        if _MENU_FOLLOWUP.fullmatch(clause):
            continue
        name = named_menu_query(clause)
        if not name and (available := re.fullmatch(r"(?:quan )?co ban (.+) khong", clause)):
            name = menu_name_key(available[1])
        return f"{name} {followup[1]}" if name else message
    return message


def resume_cart_size(message: str, history: list[dict]) -> str:
    choice = re.fullmatch(r"(?:(?:chon|lay|to|phan|size|co)\s+)*(nho|lon)",
                          re.sub(_POLITENESS, "", normalize_chat_text(message).rstrip(".!?")))
    if not choice or len(history) < 2:
        return message
    previous, reply = history[-2:]
    size_prompts = reply["content"].count(CART_SIZE_PROMPT) + reply["content"].count(CART_SIZE_REMINDER)
    if previous["role"] != "user" or reply["role"] != "assistant" or size_prompts != 1:
        return message

    clauses = split_chat_clauses(previous["content"])
    orders = [(index, parse_cart_lines(body)) for index, clause in enumerate(clauses)
              if (body := cart_command_body(clause)) is not None]
    if len(orders) != 1:
        return message
    index, lines = orders[0]
    noodles = [line for line in lines if line.name.startswith("mi cay ") and not line.name.endswith((" nho", " lon"))]
    if len(noodles) != 1:
        return message

    items = []
    for line in lines:
        name = f"{line.name} {choice[1]}" if line == noodles[0] else line.name
        spice = f" cap {line.spicy_level}" if line.spicy_level is not None else ""
        items.append(f"{line.quantity} {name}{spice}")
    clauses[index] = "them " + " voi ".join(items)
    return ", ".join(clauses)
