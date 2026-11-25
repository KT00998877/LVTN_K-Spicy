from __future__ import annotations

from unittest.mock import AsyncMock, Mock

import pytest
import api.chat as chat_api
from core.gemini_provider import FunctionCallResult
from core.intent_classifier import IntentResult, IntentType
from core.laravel_client import ToolRegistry, ToolResult
from schemas import ChatRequest
from services.chat_service import BusinessToolService, cart_write_issue, detect_intent, detect_intents


@pytest.mark.parametrize("size", ["", " lớn"])
async def test_shorthand_order_and_promotion_use_live_menu(monkeypatch, size):
    drink = {"id": 51, "name": "7-Up", "is_available": True, "price": 20000}
    small = {"id": 11, "name": "Mì cay bạch tuộc nhỏ", "is_available": True, "price": 89000}
    large = {"id": 12, "name": "Mì cay bạch tuộc lớn", "is_available": True, "price": 109000,
             "suggestions": [{"title": "Combo Mì cay bạch tuộc lớn + 7-Up", "combo_price": 120000,
                              "saving": 9000, "suggested_item": drink}]}

    async def execute(tool_name, arguments, **kwargs):
        if tool_name == "promotion_list":
            return ToolResult(tool=tool_name, success=True, data={"data": [{
                "code": "OTHERDEAL", "description": "Ưu đãi cho đơn khác",
            }]})
        if tool_name == "cart_add_item":
            return ToolResult(tool=tool_name, success=False, error_code="CONFIRMATION_REQUIRED")
        assert tool_name == "menu_lookup"
        items = [drink] if arguments["search"] == "7-up" else [small, large]
        return ToolResult(tool=tool_name, success=True, data={"data": items})

    gemini = Mock(is_configured=True)
    gemini.generate_with_functions.side_effect = AssertionError("This request uses live menu data")
    service = BusinessToolService(gemini=gemini, tool_registry=ToolRegistry(),
                                  tool_executor=Mock(execute=AsyncMock(side_effect=execute)))
    monkeypatch.setattr(chat_api, "business_tool_service", service)
    message = f"cho mk 2 tô mì btuoc{size} cấp 1 với 1 7up , có km gì ko"

    assert detect_intents(message) == ["add_to_cart", "get_promotion"]
    result = await chat_api._process_chat(ChatRequest(session_id="test", message=message, use_tools=True,
                                                     user_token="test"))

    assert "120.000" in result["reply"] and "9.000" in result["reply"]
    assert "OTHERDEAL" not in result["reply"]
    if size:
        assert result["confirmation_required"]
        assert [call["args"] for call in result["tool_calls"]] == [
            {"menu_item_id": 12, "quantity": 2, "spicy_level": 1},
            {"menu_item_id": 51, "quantity": 1},
        ]
    else:
        assert "tô nhỏ" in result["reply"] and "tô lớn" in result["reply"]
        assert "2 tô mì cay bạch tuộc cấp 1 và 1 lon 7-Up" in result["reply"]
        assert not result.get("confirmation_required")
        follow_up = await chat_api._process_chat(ChatRequest(
            session_id="test", message="tô lớn nha", use_tools=True, user_token="test",
            messages=[{"role": "user", "content": message}, {"role": "assistant", "content": result["reply"]}],
        ))
        assert follow_up["confirmation_required"]
        assert [call["args"] for call in follow_up["tool_calls"]] == [
            {"menu_item_id": 12, "quantity": 2, "spicy_level": 1},
            {"menu_item_id": 51, "quantity": 1},
        ]


async def test_multiple_reads_keep_each_result_when_gemini_is_unavailable():
    async def execute(tool_name, arguments, **kwargs):
        if tool_name == "promotion_list":
            assert arguments == {"active": True}
            return ToolResult(tool=tool_name, success=True, data={"data": [{"code": "DEAL", "description": "Giảm 10%"}]})
        assert tool_name == "menu_lookup"
        name = "7-Up" if arguments["search"] == "7-up" else "Mì cay bạch tuộc lớn"
        return ToolResult(tool=tool_name, success=True, data={"data": [{"name": name, "price": 20000, "is_available": True}]})

    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(),
                                  tool_executor=Mock(execute=AsyncMock(side_effect=execute)))
    result = await service.process_with_tools("7up giá bn và mì bt lớn còn ko, rồi xem có km gì ko")
    assert all(text in result["reply"] for text in ("7-Up", "Mì cay bạch tuộc lớn", "DEAL"))


async def test_incomplete_tool_round_asks_once_about_missing_dish():
    gemini = Mock(is_configured=True)
    gemini.generate_with_functions.side_effect = [
        FunctionCallResult(model="mock", function_calls=[
            {"name": "menu_lookup", "args": {"search": "btuoc"}},
            {"name": "menu_lookup", "args": {"search": "7up"}},
            {"name": "menu_lookup", "args": {}},
        ]),
        FunctionCallResult(model="mock", error="Model unavailable"),
    ]
    executor = AsyncMock()
    executor.execute.side_effect = [ToolResult(tool="menu_lookup", success=True, data={"data": items}) for items in (
        [], [], [{"name": "Mì cay bò nhỏ", "price": 69000, "is_available": True}],
    )]
    service = BusinessToolService(gemini=gemini, tool_registry=ToolRegistry(), tool_executor=executor)

    result = await service.process_with_tools(
        "Thêm 1 mì cay bạch tuộc vào giỏ. Quán nhận thanh toán thế nào?", user_token="test",
    )

    assert result["reply"] == "Mình chưa tìm thấy món bạn hỏi. Bạn nhắn lại tên món trên thực đơn giúp mình nhé."
    assert not result["confirmation_required"]


def test_detects_distinct_intents_without_forcing_vague_writes():
    assert detect_intents("Giá mì cay bò và thêm vào giỏ") == ["get_price", "add_to_cart"]
    assert detect_intents("Xem giỏ, rồi xem thực đơn") == ["get_cart", "get_menu"]
    assert detect_intents("Giá món này và giờ mở cửa") == ["get_price", "get_info"]
    for message in ("Không thêm vào giỏ", "order"):
        assert detect_intent(message) == "unknown"
    assert detect_intent("Tôi muốn mua gì nhỉ?") == "get_menu"


@pytest.mark.parametrize(("message", "include_limit"), [
    ("shop ơi mk ăn cay kém, tư vấn món ko cay mà ngon với giá dưới 50k nha", False),
    ("Gợi ý món không cay dưới 50.000đ", False),
    ("Gợi ý món không cay dưới 49,5k", False),
    ("Gợi ý món không cay giá tối đa 50 nghìn", True),
])
async def test_non_spicy_recommendations_stay_within_budget(monkeypatch, message, include_limit):
    def dish(name, price, *, category="mon-phu", spice=0, available=True):
        return {"name": name, "price": price, "category_slug": category,
                "spicy_level": spice, "is_available": available}

    menu = [
        dish("Mì cay bò nhỏ", 69000, category="mi-cay-han-quoc"),
        dish("Gà rán sốt cay", 45000),
        dish("Tokbokki phô mai", 45000),
        dish("Món cay", 45000, spice=2),
        dish("Thêm trứng", 10000, category="topping-them"),
        dish("Nước ngọt", 20000, category="do-uong"),
        dish("Món hết hàng", 40000, available=False),
        dish("Mandu", 50000),
        dish("Kimbap truyền thống", 45000),
    ]
    executor = AsyncMock()
    executor.execute.side_effect = [
        ToolResult(tool="menu_lookup", success=True, data={"data": items, "meta": {"last_page": 2}})
        for items in (menu[:-2], menu[-2:])
    ]
    gemini = Mock(is_configured=True)
    gemini.generate_with_functions.return_value = FunctionCallResult(model="mock", error="Gemini unavailable")
    service = BusinessToolService(gemini=gemini, tool_registry=ToolRegistry(), tool_executor=executor)
    monkeypatch.setattr(chat_api, "business_tool_service", service)

    result = await chat_api._process_chat(ChatRequest(session_id="test", message=message, use_tools=True))

    assert "Kimbap truyền thống" in result["reply"]
    assert ("Mandu" in result["reply"]) is include_limit
    assert all(item["name"] not in result["reply"] for item in menu[:-2])
    assert [call.kwargs["arguments"]["page"] for call in executor.execute.await_args_list] == [1, 2]
    gemini.generate_with_functions.assert_not_called()


async def test_non_spicy_recommendations_report_when_no_dish_matches():
    executor = AsyncMock()
    executor.execute.return_value = ToolResult(tool="menu_lookup", success=True, data={"data": []})
    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(), tool_executor=executor)

    result = await service.process_with_tools("Có món nào không cay dưới 10k không?")

    assert "chưa có món không cay" in result["reply"]
    assert "dưới 10.000đ" in result["reply"]


def test_cart_write_requires_item_and_quantity():
    assert cart_write_issue("Thêm 1 mì cay bò nhỏ vào giỏ") is None
    assert cart_write_issue("Thêm mì cay bò nhỏ vào giỏ") == "missing_quantity"
    assert cart_write_issue("Thêm 1 món này vào giỏ") == "missing_item"
    assert cart_write_issue("Thêm 1 món này cấp 3 vào giỏ") == "missing_item"
    assert cart_write_issue("Thêm 1 mì cay vào giỏ") == "missing_item"
    assert cart_write_issue("Thêm 1 vào giỏ") == "missing_item"
    assert cart_write_issue("Không thêm 1 mì cay bò vào giỏ") == "not_requested"
    assert cart_write_issue("Thêm 1 mì cay bò nhỏ vào giỏ, nhưng đừng thực hiện") == "not_requested"
    assert cart_write_issue("Thêm 1 mì cay bò nhỏ vào giỏ thôi") is None


async def test_incomplete_cart_request_clarifies_before_gemini_or_laravel():
    class Gemini:
        is_configured = True

        def generate_with_functions(self, **kwargs):
            raise AssertionError("Incomplete write must not call Gemini")

    class Executor:
        async def execute(self, **kwargs):
            raise AssertionError("Incomplete write must not call Laravel")

    service = BusinessToolService(gemini=Gemini(), tool_registry=ToolRegistry(), tool_executor=Executor())
    for message in ("Thêm mì cay bò nhỏ vào giỏ", "Thêm 1 món này vào giỏ"):
        result = await service.process_with_tools(message, user_token="test")
        assert result["intent"] == "unknown"
        assert "món nào" in result["reply"]
        assert not result.get("confirmation_required")


async def test_explicit_cart_request_still_requires_login():
    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(), tool_executor=object())
    result = await service.process_with_tools("Thêm 1 mì cay bò nhỏ vào giỏ")
    assert result["intent"] == "add_to_cart"
    assert "đăng nhập" in result["reply"]


async def test_no_write_tool_offered_for_incomplete_compound_request():
    class Gemini:
        is_configured = True
        model_name = "mock"

        def generate_with_functions(self, **kwargs):
            assert "cart_add_item" not in {tool["name"] for tool in kwargs["tools"]}
            return FunctionCallResult(model="mock", text="Giá đã được tra cứu; vui lòng nêu số lượng.")

    service = BusinessToolService(gemini=Gemini(), tool_registry=ToolRegistry(), tool_executor=object())
    result = await service.process_with_tools("Giá mì cay bò và thêm vào giỏ. Quán nhận thanh toán thế nào?", user_token="test")
    assert result["confirmation_required"] is False


async def test_ambiguous_write_from_classifier_only_asks_clarification(monkeypatch):
    classifier = type("Classifier", (), {})()
    classifier.classify = AsyncMock(return_value=IntentResult(
        intent=IntentType.BUSINESS_WRITE, confidence=0.9, route="confirmation"
    ))
    monkeypatch.setattr(chat_api, "get_intent_classifier", lambda: classifier)
    monkeypatch.setattr(chat_api.business_tool_service, "process_with_tools", AsyncMock())
    result = await chat_api._process_chat(ChatRequest(session_id="test", message="order", use_tools=True))
    assert result["intent"] == "unknown"
    chat_api.business_tool_service.process_with_tools.assert_not_awaited()


async def test_negated_cart_request_is_acknowledged_without_model_or_tools(monkeypatch):
    classifier = AsyncMock()
    tools = AsyncMock()
    monkeypatch.setattr(chat_api, "get_intent_classifier", lambda: classifier)
    monkeypatch.setattr(chat_api.business_tool_service, "process_with_tools", tools)
    result = await chat_api._process_chat(ChatRequest(session_id="test", message="Không thêm vào giỏ", use_tools=True))
    assert "không thêm" in result["reply"]
    classifier.assert_not_awaited()
    tools.assert_not_awaited()


async def test_unknown_knowledge_question_can_use_gemini_routing_to_rag(monkeypatch):
    classifier = type("Classifier", (), {})()
    classifier.classify = AsyncMock(return_value=IntentResult(
        intent=IntentType.KNOWLEDGE_QUESTION, confidence=0.82, route="rag"
    ))
    rag = AsyncMock(return_value={"intent": "unknown", "reply": "Thông tin FAQ", "model": "mock"})
    tools = AsyncMock()
    monkeypatch.setattr(chat_api, "get_intent_classifier", lambda: classifier)
    monkeypatch.setattr(chat_api.chat_service, "process_message", rag)
    monkeypatch.setattr(chat_api.business_tool_service, "process_with_tools", tools)
    await chat_api._process_chat(ChatRequest(session_id="test", message="quán có bãi xe không", use_tools=True))
    rag.assert_awaited_once()
    tools.assert_not_awaited()


async def test_mixed_static_and_price_question_gets_rag_and_tools(monkeypatch):
    tool_path = AsyncMock(return_value={"intent": "get_price", "reply": "ok", "model": "mock"})
    monkeypatch.setattr(chat_api.business_tool_service, "process_with_tools", tool_path)
    await chat_api._process_chat(ChatRequest(session_id="test", message="Địa chỉ quán và giá mì cay bò nhỏ", use_tools=True))
    assert tool_path.await_args.kwargs["use_rag"] is True


async def test_valid_write_remains_pending_until_confirmation():
    class Executor:
        async def execute(self, tool_name, arguments, **kwargs):
            if tool_name == "menu_lookup":
                return ToolResult(tool=tool_name, success=True, data={"data": [
                    {"id": 1, "name": "Mì cay bò nhỏ", "is_available": True}
                ]})
            assert arguments == {"menu_item_id": 1, "quantity": 1}
            return ToolResult(tool=tool_name, success=False, error_code="CONFIRMATION_REQUIRED")

    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(), tool_executor=Executor())
    result = await service.process_with_tools("Thêm 1 mì cay bò nhỏ vào giỏ", user_token="test")
    assert result["confirmation_required"] is True
    assert result["tool_calls"][0]["error_code"] == "CONFIRMATION_REQUIRED"
