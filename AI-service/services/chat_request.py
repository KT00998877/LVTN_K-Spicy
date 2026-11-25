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
_CART_PREFIX = re.compile(
    r"^(?:(?:shop|quan)(?:\s+oi)?\s+)?"
    r"(?:them(?:\s+(?:cho\s+)?minh)?|cho\s+(?:minh|toi|em|anh|chi)|"
    r"(?:minh|toi|em)\s+(?:muon\s+)?(?:goi|dat|mua))\s+"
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
    clause = re.sub(_POLITENESS, "", clause)
    prefix = _CART_PREFIX.match(clause)
    if prefix:
        body = clause[prefix.end():]
        if re.match(r"[0-9]+\s", body) or re.search(r"\bgio(?: hang)?$", body):
            return re.sub(r"(?:^|\s)(?:vao\s+)?gio(?: hang)?$", "", body).strip()
    return None


def menu_name_key(name: str) -> str:
    name = normalize_chat_text(name)
    name = re.sub(r"\b(mi(?: cay)?) bt\b", r"\1 bach tuoc", name)
    name = re.sub(r"^mi (?=(?:bo|ga|cha ca|hai san|tom|muc|bach tuoc|xuc xich|thap cam)\b)", "mi cay ", name)
    name = re.sub(r"\s+(?:size|co)\s+(?=nho\b|lon\b)", " ", name)
    return name


def named_menu_query(clause: str) -> str | None:
    clause = re.sub(_POLITENESS, "", clause)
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


def parse_cart_lines(body: str) -> list[CartLine]:
    lines = []
    for part in re.split(r"\s*(?:,\s*(?:(?:voi|va|cung)\s+)?|\+|\b(?:voi|va|cung)\b)\s*(?=[0-9]+\s)", body):
        item = re.fullmatch(r"([0-9]{1,2})\s+(?:(?:to|phan|suat|mon|cai|lon|ly|chai)\s+)?(.+)", part)
        if not item or not 1 <= int(item[1]) <= 99:
            return []
        name = item[2]
        spice = re.search(r"\s+cap(?:\s+cay)?\s+([0-9]+)\b", name) if name.startswith("mi ") else None
        spicy_level = int(spice[1]) if spice else None
        if spice:
            if spicy_level > 7:
                return []
            name = (name[:spice.start()] + name[spice.end():]).strip()
        name = menu_name_key(re.sub(_POLITENESS, "", name))
        if name in {"", "vao", "mi", "mi cay", "mon", "mon nay", "nay", "no", "do", "topping"}:
            return []
        lines.append(CartLine(name, int(item[1]), spicy_level))
    return lines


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
