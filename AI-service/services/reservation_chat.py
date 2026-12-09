"""Answer reservation questions using Laravel's read-only availability endpoint."""
from __future__ import annotations

import re
from datetime import date, datetime, timedelta
from zoneinfo import ZoneInfo

from core.laravel_client import ToolExecutor, ToolResult
from services.chat_request import normalize_chat_text


_ZONE = ZoneInfo("Asia/Ho_Chi_Minh")
_RELATIVE_DAY = re.compile(r"\b(hom nay|(?:sang|trua|chieu|toi|dem) nay|ngay mai|mai|ngay kia|mot)\b")
_DATE = re.compile(r"\b(\d{4}-\d{2}-\d{2}|\d{1,2}/\d{1,2}(?:/\d{4})?)\b")
_WEEKDAY = re.compile(r"\b(thu\s+(?:[2-7]|hai|ba|tu|nam|sau|bay)|chu nhat)\b")
_WEEKDAYS = {"hai": 0, "ba": 1, "tu": 2, "nam": 3, "sau": 4, "bay": 5}
_PERIOD = r"sang|trua|chieu|toi|dem"
_TIME = re.compile(
    rf"\b(?:(?P<before>{_PERIOD})\s+(?:(?:nay|mai|hom nay|ngay mai)\s+)?)?(?P<hour>\d{{1,2}})\s*"
    rf"(?:[h:]\s*(?P<hmin>\d{{1,2}})?|gio(?:\s+(?P<gmin>\d{{1,2}})(?:\s+phut)?)?)"
    rf"(?:\s+(?P<after>{_PERIOD}))?\b"
)
_GUESTS = re.compile(r"\b(\d{1,2})\s*(?:nguoi|khach)\b")
_LOCATION = re.compile(r"\btang\s*([12])\b")
_CAPABILITY = re.compile(r"\b(?:ho tro|co the|co nhan)\b.*\bdat (?:ban|cho)\b|\bdat (?:ban|cho)\b.*\bduoc khong\b")
_CHANGE = re.compile(r"\b(?:doi|chuyen)\s+(?:sang|thanh)\b")
_FORM_ACTION = {"type": "reservation_form", "label": "Đặt bàn", "title": "Đặt bàn tại K-Spicy"}
_LEGACY_FORM_REPLY = "Bạn bấm Đặt bàn để chọn ngày, giờ và gửi yêu cầu nhé."


def _recent_booking_turns(history: list[dict]) -> list[tuple[str, dict]]:
    turns = []
    for index in range(len(history) - 2, -1, -2):
        customer, assistant = history[index:index + 2]
        prefill = assistant.get("reservation_prefill")
        if customer["role"] != "user" or assistant["role"] != "assistant":
            break
        if prefill is None and assistant["content"] != _LEGACY_FORM_REPLY:
            break
        turns.append((customer["content"], prefill or {}))
    return list(reversed(turns))


def is_reservation_followup(message: str, history: list[dict]) -> bool:
    if not _recent_booking_turns(history):
        return False
    remaining = normalize_chat_text(message).rstrip(".?! ")
    if re.fullmatch(r"\d{1,2}|con (?:ban )?khong", remaining):
        return True
    remaining = _CHANGE.sub(" ", remaining)
    for pattern in (_DATE, _TIME, _RELATIVE_DAY, _WEEKDAY, _GUESTS, _LOCATION):
        remaining = pattern.sub(" ", remaining)
    remaining = " ".join(remaining.split())
    return remaining != normalize_chat_text(message).rstrip(".?! ") and bool(
        re.fullmatch(r"(?:(?:minh|toi|em|di|co|khoang|luc|o|con|ban|khong|nhe|nha|a)\s*)*", remaining)
    )


def _parse_fields(message: str, today: date) -> dict:
    text = _CHANGE.sub(" ", normalize_chat_text(message))
    fields: dict = {}
    if specific := _DATE.search(text):
        raw = specific[1]
        try:
            if "/" in raw:
                day, month, *year = map(int, raw.split("/"))
                fields["date"] = date(year[0] if year else today.year, month, day).isoformat()
            else:
                fields["date"] = date.fromisoformat(raw).isoformat()
        except ValueError:
            pass
    elif relative := _RELATIVE_DAY.search(text):
        offset = {"ngay mai": 1, "mai": 1, "ngay kia": 2, "mot": 2}.get(relative[1], 0)
        fields["date"] = (today + timedelta(days=offset)).isoformat()
    elif weekday := _WEEKDAY.search(text):
        name = weekday[1].split()[-1]
        day = 6 if name == "nhat" else int(name) - 2 if name.isdigit() else _WEEKDAYS[name]
        fields["date"] = (today + timedelta(days=(day - today.weekday()) % 7)).isoformat()
    if match := _TIME.search(text):
        hour = int(match["hour"])
        minute = int(match["hmin"] or match["gmin"] or 0)
        period = match["after"] or match["before"]
        if hour < 24 and minute < 60:
            if 1 <= hour < 12 and period in {"trua", "chieu", "toi", "dem"}:
                hour += 12
            if 1 <= hour < 12 and not period and not match["hour"].startswith("0"):
                fields["time_choices"] = [f"{hour:02}:{minute:02}", f"{hour + 12:02}:{minute:02}"]
            else:
                fields["time"] = f"{hour:02}:{minute:02}"
    if guests := _GUESTS.search(text):
        fields["guest_count"] = int(guests[1])
    if location := _LOCATION.search(text):
        fields["location"] = f"Tầng {location[1]}"
    return fields


def _apply_fields(draft: dict, message: str, today: date, prefill: dict | None = None) -> None:
    fields = _parse_fields(message, today)
    bare_count = normalize_chat_text(message).rstrip(".?! ")
    if "guest_count" not in draft and re.fullmatch(r"\d{1,2}", bare_count):
        fields["guest_count"] = int(bare_count)
    saved = dict(prefill or {})
    if "time_choices" in fields:
        draft.pop("time", None)
        if saved.get("time") in fields["time_choices"]:
            fields.pop("time_choices")
        else:
            saved.pop("time", None)
    if "time" in fields or "time" in saved:
        draft.pop("time_choices", None)
    draft.update(fields)
    draft.update(saved)


def _payload(result: ToolResult) -> dict | None:
    if not result.success or not isinstance(result.data, dict):
        return None
    payload = result.data.get("data")
    return payload if isinstance(payload, dict) else None


async def reservation_reply(message: str, history: list[dict], executor: ToolExecutor) -> dict:
    today = datetime.now(_ZONE).date()
    draft: dict = {}
    turns = _recent_booking_turns(history)
    for previous, prefill in turns:
        _apply_fields(draft, previous, today, prefill)
    _apply_fields(draft, message, today)
    capability = bool(_CAPABILITY.search(normalize_chat_text(message)))
    if choices := draft.get("time_choices"):
        options = _payload(await executor.execute(tool_name="reservation_options", arguments={}))
        if options and isinstance(options.get("opens_at"), str) and isinstance(options.get("closes_at"), str):
            eligible = [time for time in choices if options["opens_at"] <= time < options["closes_at"]]
            if len(eligible) == 1:
                draft["time"] = eligible[0]
                draft.pop("time_choices")

    prefill = {key: draft[key] for key in ("date", "time", "guest_count", "location") if key in draft}
    label = date.fromisoformat(prefill["date"]).strftime("%d/%m") if "date" in prefill else None
    guests = prefill.get("guest_count")
    slot = prefill.get("time")
    area = f" ở {prefill['location'].lower()}" if "location" in prefill else ""
    introduction = "Mình có thể kiểm tra lịch trống để bạn gửi yêu cầu qua nút Đặt bàn. " if capability else ""

    if label and date.fromisoformat(prefill["date"]) < today:
        prefill.pop("date")
        reply = "Ngày đó đã qua. Bạn muốn kiểm tra ngày nào?"
    elif guests is not None and not 1 <= guests <= 20:
        prefill.pop("guest_count")
        reply = "Quán nhận từ 1 đến 20 khách mỗi lượt đặt. Bạn đi mấy người?"
    elif choices := draft.get("time_choices"):
        day = f" ngày {label}" if label else ""
        ask_guests = " Bạn đi mấy người?" if guests is None else ""
        reply = f"Bạn muốn kiểm tra lúc {choices[0]} hay {choices[1]}{day}?{ask_guests}"
    elif label is None and guests is None:
        reply = "Bạn muốn kiểm tra ngày nào và đi mấy người?"
    elif label is None:
        reply = f"Bạn muốn kiểm tra lịch ngày nào cho {guests} người?"
    elif guests is None:
        when = f"lúc {slot} ngày {label}" if slot else f"ngày {label}"
        reply = f"Bạn đi mấy người {when} để mình kiểm tra bàn trống?"
    else:
        arguments = {"date": prefill["date"], "guest_count": guests}
        if "location" in prefill:
            arguments["location"] = prefill["location"]
        data = _payload(await executor.execute(tool_name="reservation_availability", arguments=arguments))
        times = data.get("times") if data is not None else None
        if not isinstance(times, list) or any(not isinstance(value, str) or not re.fullmatch(r"(?:[01]\d|2[0-3]):[0-5]\d", value) for value in times):
            reply = "Mình chưa kiểm tra được lịch trống. Bạn có thể mở Đặt bàn để xem lại nhé."
        elif slot in times:
            reply = f"Hiện còn bàn cho {guests} người{area} lúc {slot} ngày {label}. Bạn bấm Đặt bàn để gửi yêu cầu nhé."
        elif times:
            prefill.pop("time", None)
            if slot:
                def distance(time: str) -> int:
                    hour, minute = map(int, time.split(":"))
                    target_hour, target_minute = map(int, slot.split(":"))
                    return abs((hour - target_hour) * 60 + minute - target_minute)
                alternatives = ", ".join(sorted(times, key=distance)[:3])
                reply = f"Khung {slot} ngày {label} chưa có bàn phù hợp cho {guests} người{area}. Bạn có thể chọn {alternatives}."
            else:
                reply = f"Ngày {label} còn bàn cho {guests} người{area} lúc {', '.join(times[:3])}. Bạn bấm Đặt bàn để chọn giờ nhé."
        else:
            prefill.pop("time", None)
            reply = f"Ngày {label} chưa có khung giờ trống phù hợp cho {guests} người{area}. Bạn muốn xem ngày khác không?"

    return {
        "intent": "make_reservation",
        "reply": introduction + reply,
        "model": "live-api",
        "quick_action": {**_FORM_ACTION, "prefill": prefill},
    }
