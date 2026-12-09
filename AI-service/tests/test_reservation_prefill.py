from __future__ import annotations

from datetime import datetime
import pytest
from unittest.mock import AsyncMock, Mock

import api.chat as chat_api
from core.gemini_provider import StructuredResult
from core.laravel_client import ToolRegistry, ToolResult
from schemas import ChatRequest
from services import reservation_chat, reservation_prefill
from services.chat_service import BusinessToolService


class FakeProvider:
    is_configured = True

    def __init__(self, data: dict):
        self.data = data

    def generate_structured(self, **kwargs):
        return StructuredResult(data=self.data, model="test", latency_ms=1)


@pytest.mark.asyncio
async def test_extracts_only_valid_reservation_hints(monkeypatch):
    monkeypatch.setattr(reservation_prefill, "get_gemini_provider", lambda: FakeProvider({
        "date": "2099-12-20", "time": "19:00", "guest_count": 4, "location": "Tầng 2",
    }))
    assert await reservation_prefill.extract_reservation_hints("4 người lúc 7 tối") == {
        "date": "2099-12-20", "time": "19:00", "guest_count": 4, "location": "Tầng 2",
    }
    monkeypatch.setattr(reservation_prefill, "get_gemini_provider", lambda: FakeProvider({
        "date": "2099-02-30", "time": "27:00", "guest_count": 200, "location": "VIP",
    }))
    assert await reservation_prefill.extract_reservation_hints("đặt bàn") == {}


@pytest.mark.asyncio
async def test_booking_chat_attaches_hints_to_form_action(monkeypatch):
    monkeypatch.setattr(chat_api, "_process_chat", AsyncMock(return_value={
        "intent": "make_reservation", "reply": "Mời bạn kiểm tra lịch", "model": "test",
        "quick_action": {"type": "reservation_form", "label": "Đặt bàn"},
    }))
    monkeypatch.setattr(chat_api, "extract_reservation_hints", AsyncMock(return_value={"date": "2099-12-20", "guest_count": 4}))
    reply = await chat_api.chat(ChatRequest(session_id="test", message="Đặt bàn 4 người", use_tools=True), _token="test")
    assert reply.quick_action is not None
    assert reply.quick_action.prefill == {"date": "2099-12-20", "guest_count": 4}


@pytest.fixture
def reservation_client(monkeypatch):
    class DecemberNine(datetime):
        @classmethod
        def now(cls, tz=None):
            return cls(2026, 12, 9, 11, tzinfo=tz)

    monkeypatch.setattr(reservation_chat, "datetime", DecemberNine)
    executor = Mock(execute=AsyncMock())
    monkeypatch.setattr(chat_api, "business_tool_service", BusinessToolService(
        gemini=object(), tool_registry=ToolRegistry(), tool_executor=executor,
    ))
    return executor


@pytest.mark.asyncio
async def test_booking_uses_prior_time_and_date_for_live_availability(reservation_client):
    reservation_client.execute.side_effect = [
        ToolResult(tool="reservation_options", success=True, data={"data": {"opens_at": "10:00", "closes_at": "22:00"}}),
        ToolResult(tool="reservation_availability", success=True, data={"data": {"times": ["15:00", "15:30"]}}),
    ]
    history = []

    async def send(message):
        result = await chat_api._process_chat(ChatRequest(
            session_id="test", message=message, use_tools=True, messages=history,
        ))
        history.extend([
            {"role": "user", "content": message},
            {"role": "assistant", "content": result["reply"], "reservation_prefill": result["quick_action"]["prefill"]},
        ])
        return result

    first = await send("dat ban 3h mai")
    assert first["reply"] == "Bạn đi mấy người lúc 15:00 ngày 10/12 để mình kiểm tra bàn trống?"
    assert first["quick_action"]["prefill"] == {"date": "2026-12-10", "time": "15:00"}
    capability = await send("ban ko ho tro dat ban a")
    assert "Mình có thể kiểm tra lịch trống" in capability["reply"]
    assert "15:00 ngày 10/12" in capability["reply"]
    assert reservation_client.execute.await_count == 1

    result = await send("4 người tầng 2")
    assert "Hiện còn bàn cho 4 người ở tầng 2 lúc 15:00 ngày 10/12" in result["reply"]
    assert result["quick_action"]["prefill"] == {
        "date": "2026-12-10", "time": "15:00", "guest_count": 4, "location": "Tầng 2",
    }
    reservation_client.execute.assert_awaited_with(
        tool_name="reservation_availability",
        arguments={"date": "2026-12-10", "guest_count": 4, "location": "Tầng 2"},
    )
    assert not result.get("confirmation_required")


@pytest.mark.asyncio
async def test_booking_suggests_real_alternatives_without_prefilling_unavailable_time(reservation_client):
    reservation_client.execute.return_value = ToolResult(
        tool="reservation_availability", success=True, data={"data": {"times": ["10:00", "14:30", "15:30", "16:00"]}},
    )
    result = await chat_api._process_chat(ChatRequest(
        session_id="test", message="Đặt bàn mai 15h cho 4 người", use_tools=True,
    ))
    assert "Bạn có thể chọn 14:30, 15:30, 16:00" in result["reply"]
    assert result["quick_action"]["prefill"] == {"date": "2026-12-10", "guest_count": 4}


@pytest.mark.asyncio
@pytest.mark.parametrize("times, reply", [
    ([], "Ngày 10/12 chưa có khung giờ trống phù hợp"),
    (["11:00", "11:30"], "Ngày 10/12 còn bàn cho 2 người lúc 11:00, 11:30."),
    (None, "Mình chưa kiểm tra được lịch trống."),
])
async def test_day_availability_reports_the_api_result(reservation_client, times, reply):
    reservation_client.execute.return_value = ToolResult(
        tool="reservation_availability", success=times is not None, data={"data": {"times": times}},
    )
    result = await chat_api._process_chat(ChatRequest(
        session_id="test", message="Mai còn bàn cho 2 người không?", use_tools=True,
    ))
    assert result["reply"].startswith(reply)
    assert result["quick_action"]["prefill"] == {"date": "2026-12-10", "guest_count": 2}


def test_reservation_short_followups_do_not_capture_unrelated_questions():
    history = [
        {"role": "user", "content": "Đặt bàn mai"},
        {"role": "assistant", "content": "Bạn đi mấy người?", "reservation_prefill": {"date": "2026-12-10"}},
    ]
    assert reservation_chat.is_reservation_followup("đổi sang 3 giờ chiều", history)
    assert not reservation_chat.is_reservation_followup("mai quán mở cửa mấy giờ?", history)
    assert not reservation_chat.is_reservation_followup("mai có bán mì cay không?", history)
