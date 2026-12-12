"""Regression tests for multi-turn cart drafts.

These reproduce the conversations customers actually had with the bot:
it forgot the half-filled order as soon as it paraphrased its own question,
and it could not read a combined answer like "lon, 2, 3".
"""
from __future__ import annotations

import pytest

from services.chat_request import (
    CartDraft,
    active_cart_draft,
    draft_from_metadata,
    draft_to_metadata,
    single_cart_draft,
    _apply_cart_followup,
)


def test_verbless_order_with_trailing_amount_is_understood():
    # "mi cay lon 3 độ 1 cái" previously fell through to the intent router.
    assert single_cart_draft("mi cay lon 3 do 1 cai") == CartDraft("mi cay lon", 1, 3)


def test_noodle_type_alone_starts_an_order_but_questions_do_not():
    assert single_cart_draft("mi cay bo") == CartDraft("mi cay bo", None, None)
    assert single_cart_draft("my cay bo") == CartDraft("mi cay bo", None, None)
    assert single_cart_draft("mi cay bo gia bao nhieu") is None
    assert single_cart_draft("mi cay bo con khong") is None


@pytest.mark.parametrize("answer", ["lon", "to lon", "size lon"])
def test_size_answer_is_applied(answer):
    draft = CartDraft("mi cay bo", None, None)
    assert _apply_cart_followup(draft, answer) == CartDraft("mi cay bo lon", None, None)


def test_combined_answer_fills_several_slots_at_once():
    draft = CartDraft("mi cay bo", None, None)
    assert _apply_cart_followup(draft, "lon, 2, 3") == CartDraft("mi cay bo lon", 2, 3)
    assert _apply_cart_followup(draft, "2 phan cap 4") == CartDraft("mi cay bo", 2, 4)


def test_single_number_is_spice_when_quantity_is_known():
    draft = CartDraft("mi cay bo lon", 1, None)
    assert _apply_cart_followup(draft, "3") == CartDraft("mi cay bo lon", 1, 3)


def test_history_recovery_survives_a_paraphrased_question():
    # The assistant question is not one of the exact templates, yet it is a
    # clarification, so the draft must still be recovered.
    history = [
        {"role": "user", "content": "mi cay bo"},
        {"role": "assistant", "content": "Bạn muốn chọn mì cay bò loại nhỏ hay lớn, số lượng bao nhiêu và cấp độ cay từ 0 đến 7?"},
        {"role": "user", "content": "lon"},
        {"role": "assistant", "content": "Bạn chọn cấp cay nhé?"},
    ]
    assert active_cart_draft(history) == CartDraft("mi cay bo lon", None, None)


def test_structured_draft_wins_over_text_scanning():
    history = [
        {"role": "user", "content": "mi cay bo"},
        {"role": "assistant", "content": "Bạn muốn chọn loại nào?"},
    ]
    metadata = {"name": "mi cay bo", "quantity": 2, "spicy_level": 3}
    assert active_cart_draft(history, metadata) == CartDraft("mi cay bo", 2, 3)
    assert active_cart_draft([], metadata) == CartDraft("mi cay bo", 2, 3)


def test_draft_metadata_round_trip():
    draft = CartDraft("mi cay bo", 2, 3)
    assert draft_from_metadata(draft_to_metadata(draft)) == draft
    assert draft_to_metadata(None) is None
    assert draft_from_metadata({"name": "mi cay bo", "quantity": 500, "spicy_level": 9}) == CartDraft("mi cay bo", None, None)
