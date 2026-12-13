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
_CART_DESTINATION_PREFIX = re.compile(r"^vao\s+gio(?:\s+hang)?\b\s*")
_CART_DESTINATION_SUFFIX = re.compile(r"(?:^|\s)(?:vao\s+)?gio(?:\s+hang)?$")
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


@dataclass(frozen=True)
class CartCommand:
    item_text: str
    explicit_cart_destination: bool = False


def parse_cart_command(clause: str) -> CartCommand | None:
    """Recognize a cart action and its explicit destination in a normalized clause."""
    clause = re.sub(_POLITENESS, "", clause.rstrip("?!., "))
    prefix = _CART_PREFIX.match(clause)
    if prefix:
        body = clause[prefix.end():]
        if not re.match(r"^(?:\d+\s+)?(?:ban|cho)\b", body):
            if destination := _CART_DESTINATION_PREFIX.match(body):
                return CartCommand(body[destination.end():], explicit_cart_destination=True)
            if destination := _CART_DESTINATION_SUFFIX.search(body):
                return CartCommand(body[:destination.start()].strip(), explicit_cart_destination=True)
            if re.match(r"[0-9]+\s", body):
                return CartCommand(body)
    if order := _FOOD_ORDER_PREFIX.match(clause):
        body = clause[order.end():]
        asks_question = re.search(
            r"\b(?:bao nhieu(?: tien)?|o dau|nhu the nao|(?:con(?: hang)?|duoc) khong|"
            r"(?:gi|nao)(?:\s+(?:nhi|vay|ngon))?)$",
            body,
        )
        if _FOOD_ORDER_ITEM.match(body) and not asks_question:
            if destination := _CART_DESTINATION_SUFFIX.search(body):
                return CartCommand(body[:destination.start()], explicit_cart_destination=True)
            return CartCommand(body)
    # No verb, but a dish name plus an explicit amount ("mi cay lon 3 do 1 cai")
    # is still an order. Requiring a unit avoids treating a bare dish name as one.
    bare = _FOOD_ORDER_ITEM.match(_fix_noodle_typo(clause))
    if bare and re.search(r"\b\d+\s*(?:" + _DISH_UNITS + r")\b", clause):
        return CartCommand(clause)
    # A specific noodle type alone ("mi cay bo") starts an order too: the bot
    # then asks for size, quantity and spice level. Questions stay out of it.
    if (
        re.match(r"^(?:my|mi)(?:\s+cay)?\s+(?:" + _NOODLE_TYPE.pattern + r")\s*$", _fix_noodle_typo(clause))
        and not re.search(r"\b(?:bao nhieu(?: tien)?|gia|con(?: hang)? khong|co khong|o dau)\b", clause)
    ):
        return CartCommand(clause)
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
    if quantity is None:
        # "mi cay lon 1 cai": the amount can trail the dish name. "lon" is left
        # out on purpose because it doubles as the bowl size.
        trailing = re.search(r"\s+(\d+)\s+(?:to|phan|suat|mon|cai|ly|chai)\b", body)
        if trailing:
            quantity = int(trailing[1])
            name = f"{body[:trailing.start()]} {body[trailing.end():]}"
    name = menu_name_key(re.sub(r"^mon\s+", "", name.strip()))
    name = _fix_noodle_typo(name)
    if name in _UNSPECIFIED_ITEMS and name != "mi cay":
        name = ""
    return CartDraft(name, quantity, spicy_level)


# Common misspellings for the dish type. "my cay bo" (y instead of ì) is the
# most frequent typo, so it is folded before any matching happens.
_NOODLE_TYPO = re.compile(r"^my(\s+cay)?(\s|$)|^mi cay(\s|$)")
_SIZE_WORD = re.compile(r"^(?:to|phan|size|co)\s+")
_SIZE_VALUE = r"(nho|lon)"
_SPICE_ONLY = re.compile(r"^(?:" + _SPICE_OPTION + r")$")
_QUANTITY_ONLY = re.compile(r"^(\d+)(?:\s+(?:" + _DISH_UNITS + r"))?$")


def _fix_noodle_typo(name: str) -> str:
    return re.sub(r"^my(\s+cay)?(?=\s|$)", "mi cay", name)


def _apply_cart_followups(draft: CartDraft, messages: list[str]) -> CartDraft | None:
    """Apply one or more follow-up replies to a draft.

    A customer rarely answers one slot per turn: "lon, 2, 3" means size, quantity
    and spice level at once. Every token group is matched independently, in any
    order, instead of demanding the whole reply be a single field.
    """
    current: CartDraft | None = draft
    for message in messages:
        if current is None:
            return None
        updated = _apply_cart_followup(current, message)
        if updated is not None and updated.spicy_level is not None and updated.spicy_level > 7:
            continue
        current = updated
    return current


def single_cart_draft(message: str) -> CartDraft | None:
    clauses = split_chat_clauses(message)
    if len(clauses) != 1:
        return None
    command = parse_cart_command(clauses[0])
    if command is None or re.search(r"\b(?:va|voi|cung)\s+\d|[,;+]", command.item_text):
        return None
    return _cart_draft(command.item_text)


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
    if not choice:
        return None

    # Read each slot independently, wherever it appears in the reply, so a
    # combined answer ("lon 2 cap 3", "2,3", "lon, 2, 3") fills everything at
    # once instead of needing one field per turn.
    name = draft.name
    quantity = draft.quantity
    spice = draft.spicy_level
    touched = False

    if spice_match := re.search(r"(?<!\S)(?:" + _SPICE_OPTION + r")", choice):
        spice = int(spice_match[1] or spice_match[2])
        touched = True
        choice = f"{choice[:spice_match.start()]} {choice[spice_match.end():]}"
    if quantity_match := re.search(r"(?<!\S)(\d+)\s+(?:" + _DISH_UNITS + r")\b", choice):
        quantity = int(quantity_match[1])
        touched = True
        choice = f"{choice[:quantity_match.start()]} {choice[quantity_match.end():]}"
    if size := re.search(r"\b(?:" + _SIZE_VALUE + r")\b", choice):
        if name.startswith("mi cay "):
            name = re.sub(r"\s+(?:nho|lon)$", "", name) + f" {size[1]}"
            touched = True
            choice = f"{choice[:size.start()]} {choice[size.end():]}"
    if re.search(r"\bkhong cay\b", choice):
        spice = 0
        touched = True
        choice = re.sub(r"\bkhong cay\b", " ", choice)

    # Whatever is left: a dish name (when the draft still lacks one) and bare
    # numbers, which fill the remaining slots in order.
    rest = re.sub(r"\s*(?:,|;|\bvà\b|\bva\b|\bvoi\b|\bcung\b|\+)\s*", " ", choice).strip()
    if rest and (draft.needs_item or name in {"", "mi cay"}) and (item := _cart_draft(rest)) and not item.needs_item:
        name = item.name
        spice = item.spicy_level if item.spicy_level is not None else spice
        quantity = item.quantity if item.quantity is not None else quantity
        touched = True
        rest = ""
    bare = [int(value) for value in re.findall(r"(?<!\S)(\d+)(?!\S)", rest)]
    if bare:
        touched = True
    if len(bare) == 1 and quantity is not None and spice is None and bare[0] <= 7:
        spice = bare[0]
        bare = []
    # "2,3" with both slots open: the first number is the quantity.
    if len(bare) == 2 and spice is None and bare[1] <= 7:
        quantity, spice = bare
        bare = []
    for value in bare:
        if quantity is None:
            quantity = value
        elif spice is None and 0 <= value <= 7:
            spice = value
        else:
            quantity = value

    if not touched:
        return None
    if quantity is not None and not 1 <= quantity <= 99:
        return None
    return CartDraft(_fix_noodle_typo(name), quantity, spice)


def draft_from_metadata(pending_draft: dict | None) -> CartDraft | None:
    """Rebuild a draft from the structured value stored by the previous turn."""
    if not isinstance(pending_draft, dict):
        return None
    name = str(pending_draft.get("name") or "").strip()
    if not name:
        return None
    quantity = pending_draft.get("quantity")
    spice = pending_draft.get("spicy_level")
    return CartDraft(
        _fix_noodle_typo(menu_name_key(name)),
        int(quantity) if isinstance(quantity, (int, float)) and 1 <= int(quantity) <= 99 else None,
        int(spice) if isinstance(spice, (int, float)) and 0 <= int(spice) <= 7 else None,
    )


def draft_to_metadata(draft: CartDraft | None) -> dict | None:
    """Serialize a draft so the caller can send it back on the next message."""
    if draft is None:
        return None
    return {"name": draft.name, "quantity": draft.quantity, "spicy_level": draft.spicy_level}


# A clarification is any assistant turn that asks for missing order details.
# Matching by shape (question + order words) instead of exact template text lets
# a paraphrased model reply still carry the draft forward.
_CLARIFICATION_HINT = re.compile(
    r"(nho hay lon|co nao|bao nhieu|cap (?:do )?cay|ten mon|mon nao|loai mi|"
    r"chon to|so luong|may phan)",
)


def _is_clarification(reply: str) -> bool:
    normalized = normalize_diacritics(reply)
    return bool("?" in reply and _CLARIFICATION_HINT.search(normalized))


def active_cart_draft(history: list[dict], pending_draft: dict | None = None) -> CartDraft | None:
    """Recover a draft from consecutive clarification turns in this session.

    The structured `pending_draft` sent by the caller wins: it survives a
    model that paraphrases its question. Text scanning stays as the fallback
    for clients that do not send it.
    """
    structured = draft_from_metadata(pending_draft)
    prompts = (
        CART_QUANTITY_PROMPT, CART_ITEM_PROMPT, CART_NOODLE_PROMPT, CART_SPICE_PROMPT, CART_SIZE_PROMPT,
        CART_SIZE_REMINDER, "Bạn muốn thêm món nào và bao nhiêu phần?",
        "Bạn muốn xem thông tin hay thêm món vào giỏ? Nếu muốn thêm món, hãy cho mình tên món và số lượng nhé.",
    )
    followups = []
    end = len(history) if len(history) % 2 == 0 else len(history) - 1
    for index in range(end - 2, -1, -2):
        previous, reply = history[index:index + 2]
        if previous["role"] != "user" or reply["role"] != "assistant":
            return structured
        if not any(prompt in reply["content"] for prompt in prompts) and not _is_clarification(reply["content"]):
            return structured
        draft = single_cart_draft(previous["content"])
        if draft is not None:
            return _apply_cart_followups(draft, list(reversed(followups))) or structured
        followups.append(previous["content"])
    return structured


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
    orders = [(index, parse_cart_lines(command.item_text)) for index, clause in enumerate(clauses)
              if (command := parse_cart_command(clause)) is not None]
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
