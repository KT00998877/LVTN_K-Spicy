from __future__ import annotations

from unittest.mock import AsyncMock, Mock

import pytest
import api.chat as chat_api
from core.gemini_provider import FunctionCallResult
from core.intent_classifier import IntentType
from core.laravel_client import ToolRegistry, ToolResult
from schemas import ChatRequest
from services.chat_request import named_menu_query
from services.chat_service import BusinessToolService, cart_write_issue, detect_intent, detect_intents


@pytest.mark.parametrize("question,name", [("có bán bún riêu không?", "bún riêu"), ("co ban bun rieu khong", "bun rieu")])
async def test_menu_availability_uses_live_menu_and_distinguishes_missing_from_sold_out(question, name):
    executor = AsyncMock()
    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(), tool_executor=executor)
    assert detect_intents(question) == ["get_menu"]
    executor.execute.return_value = ToolResult(tool="menu_lookup", success=True, data={"data": [
        {"name": "Mì cay", "is_available": True, "price": 69000},
    ]})
    assert (await service.process_with_tools(question))["reply"] == f"Quán không bán {name}."
    assert executor.execute.call_args.kwargs["arguments"]["search"] == name
    executor.execute.return_value = ToolResult(tool="menu_lookup", success=True, data={"data": [
        {"name": "Bún riêu", "is_available": False, "price": 45000},
    ]})
    assert "tạm hết" in (await service.process_with_tools(question))["reply"]
    executor.execute.return_value = ToolResult(tool="menu_lookup", success=False)
    assert "thử lại" in (await service.process_with_tools(question))["reply"]


async def test_missing_thai_noodles_suggests_live_seafood_menu_without_repeating_sizes(monkeypatch):
    executor = AsyncMock()
    executor.execute.side_effect = [
        ToolResult(tool="menu_lookup", success=True, data={"data": []}),
        ToolResult(tool="menu_lookup", success=True, data={"data": [
            {"name": "Mì cay gà nhỏ", "is_available": True, "price": 65000},
            {"name": "Mì cay tôm nhỏ", "is_available": False, "price": 69000},
            {"name": "Mì cay hải sản nhỏ", "is_available": True, "price": 79000},
            {"name": "Mì cay bạch tuộc nhỏ", "is_available": True, "price": 89000},
            {"name": "Mì cay hải sản lớn", "is_available": True, "price": 99000},
        ]}),
    ]
    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(), tool_executor=executor)
    monkeypatch.setattr(chat_api, "business_tool_service", service)

    result = await chat_api._process_chat(ChatRequest(
        session_id="test", message="có bán bún thái không", use_tools=True,
    ))
    reply = result["reply"]
    assert reply.startswith("Quán không bán bún thái.")
    assert reply.index("Mì cay hải sản nhỏ, 79.000 đ") < reply.index("Mì cay gà nhỏ")
    assert "Mì cay bạch tuộc nhỏ" in reply
    assert "Mì cay hải sản lớn" not in reply
    assert "Mì cay tôm nhỏ" not in reply


@pytest.mark.parametrize("question", ["mì cay rẻ nhất là bao nhiêu?", "mi cay re nhat gia bn"])
async def test_cheapest_noodle_uses_available_dishes_and_effective_price_across_pages(question):
    executor = AsyncMock()
    executor.execute.side_effect = [
        ToolResult(tool="menu_lookup", success=True, data={"data": [
            {"name": "Mì cay gà nhỏ", "is_available": False, "price": 45000},
        ], "meta": {"last_page": 2}}),
        ToolResult(tool="menu_lookup", success=True, data={"data": [
            {"name": "Mì cay bò lớn", "is_available": True, "price": 60000},
            {"name": "Mì cay tôm nhỏ", "is_available": True, "price": 65000},
        ]}),
    ]
    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(), tool_executor=executor)
    result = await service.process_with_tools(question)
    assert "Mì cay bò lớn" in result["reply"] and "60.000" in result["reply"]
    assert [call.kwargs["arguments"]["page"] for call in executor.execute.call_args_list] == [1, 2]
    assert executor.execute.call_args.kwargs["arguments"]["sort"] == "price_asc"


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
    gemini.generate_with_functions.assert_called_once()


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
    assert cart_write_issue("Tôi muốn gọi mì cay gà vào giỏ") == "missing_quantity"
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
    for message, expected in (
        ("Thêm mì cay bò nhỏ vào giỏ", "Bạn muốn thêm bao nhiêu phần?"),
        ("Thêm 1 món này vào giỏ", "Bạn muốn thêm món nào?"),
    ):
        result = await service.process_with_tools(message, user_token="test")
        assert result["intent"] == "unknown"
        assert result["reply"] == expected
        assert not result.get("confirmation_required")


async def test_natural_food_requests_ask_for_type_or_quantity(monkeypatch):
    executor = Mock(execute=AsyncMock(side_effect=AssertionError("Incomplete order should not call Laravel")))
    monkeypatch.setattr(chat_api, "business_tool_service", BusinessToolService(
        gemini=object(), tool_registry=ToolRegistry(), tool_executor=executor,
    ))
    history = []
    for message, reply in (
        ("mình muốn mua mì cay", "Bạn muốn chọn loại mì cay nào?"),
        ("gà", "Bạn muốn thêm bao nhiêu phần?"),
        ("đặt giúp mình mì cay gà", "Bạn muốn thêm bao nhiêu phần?"),
        ("3 độ", "Cấp cay 3 nhé. Bạn muốn thêm bao nhiêu phần?"),
    ):
        result = await chat_api._process_chat(ChatRequest(
            session_id="test", message=message, use_tools=True, user_token="test", messages=history,
        ))
        assert result["reply"] == reply
        assert not result.get("confirmation_required")
        history.extend([{"role": "user", "content": message}, {"role": "assistant", "content": reply}])
    assert detect_intent("mình muốn mua mì cay gà giá bao nhiêu?") == "get_price"
    assert named_menu_query("minh muon mua mi cay ga gia bao nhieu") == "mi cay ga"


@pytest.mark.parametrize("message", ["Đặt bàn giúp mình", "Mình muốn đặt 2 bàn"])
async def test_booking_offers_form_without_claiming_a_booking(message):
    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(), tool_executor=object())
    result = await service.process_with_tools(message)
    assert result["intent"] == "make_reservation"
    assert result["quick_action"]["type"] == "reservation_form"
    assert result["reply"] == "Bạn muốn kiểm tra ngày nào và đi mấy người?"


@pytest.mark.parametrize("message, reply", [
    ("Đặt luôn đơn giúp mình nhé", "Mình chưa thể đặt đơn thay bạn. Mình có thể giúp thêm món vào giỏ để bạn tự đặt."),
    ("Thanh toán hộ mình", "Mình chưa thể thanh toán thay bạn. Bạn mở đơn hàng cần thanh toán để tiếp tục nhé."),
])
async def test_unavailable_actions_give_a_specific_next_step(monkeypatch, message, reply):
    tools = AsyncMock()
    monkeypatch.setattr(chat_api.business_tool_service, "process_with_tools", tools)
    result = await chat_api._process_chat(ChatRequest(session_id="test", message=message, use_tools=True))
    assert result["intent"] == IntentType.UNSUPPORTED
    assert result["reply"] == reply
    tools.assert_not_awaited()


@pytest.mark.parametrize("legacy_history", [False, True])
async def test_cart_context_tracks_dish_spice_quantity_and_size_across_turns(monkeypatch, legacy_history):
    async def execute(tool_name, arguments, **kwargs):
        if tool_name == "menu_lookup":
            return ToolResult(tool=tool_name, success=True, data={"data": [
                {"id": 11, "name": "Mì cay gà nhỏ", "is_available": True, "price": 65000},
                {"id": 12, "name": "Mì cay gà lớn", "is_available": True, "price": 95000},
            ]})
        assert tool_name == "cart_add_item"
        assert arguments == {"menu_item_id": 12, "quantity": 2, "spicy_level": 3}
        return ToolResult(tool=tool_name, success=False, error_code="CONFIRMATION_REQUIRED")

    executor = Mock(execute=AsyncMock(side_effect=execute))
    service = BusinessToolService(gemini=object(), tool_registry=ToolRegistry(), tool_executor=executor)
    monkeypatch.setattr(chat_api, "business_tool_service", service)
    history = []

    async def send(message):
        history.append({"role": "user", "content": message})
        result = await chat_api._process_chat(ChatRequest(
            session_id="test", message=message, use_tools=True, user_token="test", messages=history,
        ))
        history.append({"role": "assistant", "content": result["reply"]})
        return result

    if legacy_history:
        history.extend([
            {"role": "user", "content": "tôi muốn thêm món mì cay gà vào giỏ"},
            {"role": "assistant", "content": "Bạn muốn thêm món nào và bao nhiêu phần? Mình cần số lượng trước khi chuẩn bị giỏ hàng nhé."},
            {"role": "user", "content": "3 độ"},
            {"role": "assistant", "content": "Bạn muốn xem thông tin hay thêm món vào giỏ? Nếu muốn thêm món, hãy cho mình tên món và số lượng nhé."},
        ])
    else:
        assert (await send("tôi muốn thêm món mì cay gà vào giỏ"))["reply"] == "Bạn muốn thêm bao nhiêu phần?"
        assert (await send("9 độ"))["reply"] == "Bạn chọn cấp cay từ 0 đến 7 nhé."
        assert (await send("3 độ"))["reply"] == "Cấp cay 3 nhé. Bạn muốn thêm bao nhiêu phần?"
    executor.execute.assert_not_awaited()
    assert "tô nhỏ hay tô lớn" in (await send("2 phần"))["reply"]
    result = await send("Tô lớn nhé")
    assert result["confirmation_required"]
    assert result["tool_calls"][0]["args"] == {"menu_item_id": 12, "quantity": 2, "spicy_level": 3}


async def test_cancelled_or_finished_cart_history_does_not_start_another_write(monkeypatch):
    tools = AsyncMock(return_value={"intent": "unknown", "reply": "Bạn muốn thêm món nào?"})
    monkeypatch.setattr(chat_api.business_tool_service, "process_with_tools", tools)
    history = [
        {"role": "user", "content": "Thêm mì cay gà lớn vào giỏ"},
        {"role": "assistant", "content": "Bạn muốn thêm bao nhiêu phần?"},
    ]
    result = await chat_api._process_chat(ChatRequest(
        session_id="test", message="Bỏ qua", use_tools=True, messages=history,
    ))
    assert result["reply"] == "Mình sẽ không thêm món nào vào giỏ."
    tools.assert_not_awaited()
    for reply in (result["reply"], "Bạn bấm Xác nhận để thêm món vào giỏ nhé."):
        await chat_api._process_chat(ChatRequest(
            session_id="test", message="2 phần", use_tools=True,
            messages=[history[0], {"role": "assistant", "content": reply}],
        ))
    assert [call.kwargs["message"] for call in tools.await_args_list] == ["2 phần", "2 phần"]


async def test_short_price_question_uses_last_named_dish_and_live_price(monkeypatch):
    executor = Mock(execute=AsyncMock(return_value=ToolResult(
        tool="menu_lookup", success=True, data={"data": [
            {"id": 12, "name": "Mì cay gà lớn", "is_available": True, "price": 95000},
        ]},
    )))
    monkeypatch.setattr(chat_api, "business_tool_service", BusinessToolService(
        gemini=object(), tool_registry=ToolRegistry(), tool_executor=executor,
    ))
    history = [
        {"role": "user", "content": "Có bán mì cay gà lớn không?"},
        {"role": "assistant", "content": "Quán có bán Mì cay gà lớn."},
    ]
    result = await chat_api._process_chat(ChatRequest(
        session_id="test", message="Món đó giá bao nhiêu?", use_tools=True, messages=history,
    ))
    assert "95,000" in result["reply"]
    assert "Mì cay gà lớn" in result["reply"]
    assert executor.execute.call_args.kwargs["arguments"]["search"] == "mi cay ga lon"
    assert not result["confirmation_required"]
    history.extend([
        {"role": "user", "content": "Món đó giá bao nhiêu?"},
        {"role": "assistant", "content": result["reply"]},
    ])
    await chat_api._process_chat(ChatRequest(
        session_id="test", message="Còn không?", use_tools=True, messages=history,
    ))
    assert executor.execute.call_args.kwargs["arguments"]["search"] == "mi cay ga lon"
    assert executor.execute.await_count == 2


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


async def test_negated_cart_request_is_acknowledged_without_model_or_tools(monkeypatch):
    tools = AsyncMock()
    monkeypatch.setattr(chat_api.business_tool_service, "process_with_tools", tools)
    result = await chat_api._process_chat(ChatRequest(session_id="test", message="Không thêm vào giỏ", use_tools=True))
    assert "không thêm" in result["reply"]
    tools.assert_not_awaited()


@pytest.mark.parametrize("message, history, reply", [
    (
        "nhưng mà tôi không ăn tỏi được",
        [
            {"role": "user", "content": "mì cay bò có tỏi không"},
            {"role": "assistant", "content": "Cả hai phần mì cay bò đều có tỏi."},
        ],
        "Cả hai phần mì cay bò đều có tỏi trong công thức.",
    ),
    ("Viết giúp mình một bài văn", [], "Mình có thể giúp bạn xem thực đơn của quán."),
    ("order", [], "Bạn muốn xem thực đơn hay thêm món vào giỏ?"),
])
async def test_unknown_message_reaches_gemini_with_read_only_tools(monkeypatch, message, history, reply):
    gemini = Mock(is_configured=True)
    gemini.generate_with_functions.side_effect = [
        FunctionCallResult(model="mock", function_calls=[{
            "name": "cart_add_item", "args": {"menu_item_id": 12, "quantity": 1},
        }]),
        FunctionCallResult(model="mock", text=reply),
    ]
    executor = Mock(execute=AsyncMock())
    service = BusinessToolService(gemini=gemini, tool_registry=ToolRegistry(), tool_executor=executor)
    rag = AsyncMock(return_value="Thông tin nhà hàng")
    monkeypatch.setattr(service, "_build_rag_context", rag)
    monkeypatch.setattr(chat_api, "business_tool_service", service)

    result = await chat_api._process_chat(ChatRequest(
        session_id="test", message=message, use_tools=True, user_token="test", messages=history,
    ))

    assert result["reply"] == reply
    assert result["tool_calls"][0]["error_code"] == "TOOL_NOT_OFFERED"
    assert not result["confirmation_required"]
    executor.execute.assert_not_awaited()
    rag.assert_awaited_once_with(message)
    call = gemini.generate_with_functions.call_args_list[0].kwargs
    assert call["history"] == history
    assert {tool["name"] for tool in call["tools"]} >= {"menu_lookup", "menu_item_detail"}
    assert "cart_add_item" not in {tool["name"] for tool in call["tools"]}
    assert "Chỉ hỗ trợ nội dung liên quan đến nhà hàng K-Spicy" in call["system_instruction"]


async def test_mixed_static_and_price_question_gets_rag_and_tools(monkeypatch):
    tool_path = AsyncMock(return_value={"intent": "get_price", "reply": "ok", "model": "mock"})
    monkeypatch.setattr(chat_api.business_tool_service, "process_with_tools", tool_path)
    await chat_api._process_chat(ChatRequest(session_id="test", message="Địa chỉ quán và giá mì cay bò nhỏ", use_tools=True))
    assert tool_path.await_args.kwargs["use_rag"] is True


@pytest.mark.parametrize("message, calls", [
    ("mì cay bò có hành và tỏi không", [
        {"name": "menu_lookup", "args": {"search": "mì cay bò"}},
    ]),
    ("Gợi ý món không cay dưới 50.000đ", [
        {"name": "menu_lookup", "args": {"max_price": 50000}},
    ]),
    ("Mình thích ăn cay nhiều, quán có món gì hợp?", [
        {"name": "menu_lookup", "args": {"category": "mi-cay-han-quoc"}},
    ]),
    ("Mì cay bò giá bao nhiêu và có khuyến mãi gì?", [
        {"name": "menu_lookup", "args": {"search": "mì cay bò"}},
        {"name": "promotion_list", "args": {}},
    ]),
    ("Đặt bàn 4 người ngày 20/12 lúc 19h", [
        {"name": "reservation_availability", "args": {"date": "2099-12-20", "guest_count": 4}},
    ]),
])
async def test_selected_read_requests_use_gemini_and_live_tools(message, calls):
    gemini = Mock(is_configured=True)
    gemini.generate_with_functions.side_effect = [
        FunctionCallResult(model="mock", function_calls=calls),
        FunctionCallResult(model="mock", text="Thông tin đã tra từ nhà hàng."),
    ]
    ingredients_query = message == "mì cay bò có hành và tỏi không"
    data = [
        {"name": "Mì cay bò nhỏ", "ingredients": [{"name": "Tỏi"}]},
        {"name": "Mì cay bò lớn", "ingredients": [{"name": "Hành"}, {"name": "Tỏi"}]},
    ] if ingredients_query else []
    executor = Mock(execute=AsyncMock(return_value=ToolResult(
        tool="read", success=True, data={"data": data},
    )))
    service = BusinessToolService(gemini=gemini, tool_registry=ToolRegistry(), tool_executor=executor)

    result = await service.process_with_tools(message)

    assert result["reply"] == "Thông tin đã tra từ nhà hàng."
    assert not result["confirmation_required"]
    assert [call.kwargs["tool_name"] for call in executor.execute.await_args_list] == [
        call["name"] for call in calls
    ]
    first_call, final_call = gemini.generate_with_functions.call_args_list
    assert "cart_add_item" not in {tool["name"] for tool in first_call.kwargs["tools"]}
    assert message in final_call.kwargs["history"][-1]["content"]
    if ingredients_query:
        response_part = final_call.kwargs["tool_history"][-1]["parts"][0]
        assert response_part["function_response"]["response"]["data"] == data
    if calls[0]["name"] == "reservation_availability":
        assert result["quick_action"]["type"] == "reservation_form"
        assert result["quick_action"]["prefill"] == calls[0]["args"]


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
