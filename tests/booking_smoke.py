"""Exercise booking against fixture providers without sending texts or charging a card."""
from datetime import datetime, timedelta
import hashlib
import hmac
import json
import re
import time
from urllib.error import HTTPError
from uuid import uuid4
from zoneinfo import ZoneInfo

PROVIDERS = {
    "MOVIES_TWILIO_ACCOUNT_SID": "AC_fixture",
    "MOVIES_TWILIO_AUTH_TOKEN": "fixture",
    "MOVIES_TWILIO_VERIFY_SERVICE_SID": "VA_fixture",
    "MOVIES_TWILIO_MESSAGING_SERVICE_SID": "MG_fixture",
    "MOVIES_STRIPE_SECRET_KEY": "sk_live_fixture_for_local_tests",
    "MOVIES_STRIPE_WEBHOOK_SECRET": "whsec_fixture_for_local_tests",
}
MEMBERS = "loader.php?members=1"
STRIPE_WEBHOOK = "loader.php?ticket-webhook=1"
PHONE = "+61491570006"


def provider_calls(workspace, action):
    log = workspace / "services.jsonl"
    calls = (json.loads(line) for line in log.read_text().splitlines())
    return [fields for operation, *fields in calls if operation == action]


def stripe(guest, kind, payment, *, live=True, signed=True):
    body = json.dumps({"type": kind, "livemode": live, "data": {"object": payment}}).encode()
    timestamp = str(int(time.time()))
    signature = hmac.new(
        PROVIDERS["MOVIES_STRIPE_WEBHOOK_SECRET"].encode(), timestamp.encode() + b"." + body, hashlib.sha256
    ).hexdigest() if signed else "invalid"
    return guest.json_request(STRIPE_WEBHOOK, headers={"Stripe-Signature": f"t={timestamp},v1={signature}"}, raw=body)


def exercise_bookings(host, workspace):
    guest = type(host)(host.origin.removesuffix("/movies/"))
    _, state = guest.json_request(MEMBERS)
    assert state["verificationReady"] and state["checkoutReady"]
    assert state["member"] is None and state["screenings"] == []
    csrf = state["csrf"]

    def action(operation, **fields):
        return guest.json_request(MEMBERS, {"action": operation, "csrf": csrf, **fields})

    try:
        guest.request("loader.php?marketing=1")
    except HTTPError as error:
        assert error.code == 403
    else:
        raise AssertionError("Guest could open the SMS updates list")

    start = (datetime.now(ZoneInfo("Australia/Perth")) + timedelta(days=8)).strftime("%Y-%m-%dT19:00")
    screening = {
        "film": "Local Festival Film", "venue": "Langley Park", "area": "city",
        "starts_at": start, "capacity": 5, "adult_price": "18.00",
        "child_price": "10.00", "concession_price": "12.00",
    }
    invalid = host.form(host.page(), "add-screening", **{**screening, "concession_price": "18.00"})
    assert "Set the concession price below the adult price." in invalid
    assert "Screening listed." in host.form(host.page(), "add-screening", **screening)
    _, updated = guest.json_request(MEMBERS)
    sample, = updated["screenings"]
    assert sample["prices"] == {"adult": 1800, "child": 1000, "concession": 1200}
    booking = {"screening": sample["id"], "request": str(uuid4()), "adult": 1, "child": 1, "concession": 2}

    assert action("checkout", **booking)[0] == 401
    assert action("send-code", mode="join", phone="08 1234 5678", name="Asha")[0] == 422
    assert action("send-code", mode="join", phone="0491 570 006", name="Asha", marketing=True,
                  countries=["India", "Unknown"], genres=["Romantic comedy"])[0] == 200
    assert action("verify-code", code="111111")[0] == 422
    status, state = action("verify-code", code="947351")
    assert status == 200 and state["member"] == {
        "phone": PHONE, "name": "Asha", "countries": ["India"], "genres": ["Romantic comedy"], "marketing": True,
    }
    assert state["csrf"] != csrf
    csrf = state["csrf"]
    assert PHONE in host.request("loader.php?marketing=1").decode()

    status, checkout = action("checkout", **booking)
    assert status == 200
    assert action("checkout", **booking) == (200, checkout)
    assert action("checkout", **{**booking, "request": str(uuid4())})[0] == 409
    assert guest.json_request(MEMBERS + "&retry=" + booking["request"])[1]["screenings"][0]["remaining"] == 5
    assert guest.json_request(MEMBERS)[1]["screenings"][0]["remaining"] == 1
    (fields, order), = provider_calls(workspace, "checkout")
    assert sum(item["price_data"]["unit_amount"] * item["quantity"] for item in fields["line_items"]) == 5200
    assert fields["client_reference_id"] == order and order in fields["success_url"]
    assert guest.json_request(MEMBERS)[1]["tickets"] == []

    confirmation = {
        "id": checkout["checkoutUrl"].rsplit("/", 1)[-1],
        "metadata": {"order_id": order},
        "client_reference_id": order,
        "mode": "payment",
        "payment_status": "paid",
        "payment_intent": "pi_fixture",
        "amount_total": 5200,
        "currency": "aud",
    }
    assert stripe(guest, "checkout.session.completed", confirmation, signed=False)[0] == 400
    assert stripe(guest, "checkout.session.completed", confirmation, live=False)[0] == 200
    assert stripe(guest, "checkout.session.completed", {**confirmation, "amount_total": 5199})[0] == 200
    assert guest.json_request(MEMBERS)[1]["tickets"] == []
    for _ in range(2):
        assert stripe(guest, "checkout.session.completed", confirmation)[0] == 200
    ticket, = guest.json_request(MEMBERS)[1]["tickets"]
    assert ticket["total"] == 4 and ticket["admitted"] == 0 and ticket["id"] == order
    code = ticket["code"]
    assert re.fullmatch("[A-Z][0-9]{5}[A-Z]{2}", code)
    (sms, _), = provider_calls(workspace, "send-pass")
    assert sms["To"] == PHONE and code in sms["Body"] and "admits 4" in sms["Body"]

    page = host.form(host.page(), "find-pass", pass_code=code.lower())
    assert "4 booked · 0 admitted · 4 remaining" in page
    page = host.form(page, "admit-pass", pass_code=code, arriving=2)
    assert "4 booked · 2 admitted · 2 remaining" in page
    page = host.form(page, "admit-pass", pass_code=code, arriving=3)
    assert "This pass has fewer admissions remaining." in page
    page = host.form(page, "admit-pass", pass_code=code, arriving=2)
    assert "4 booked · 4 admitted · 0 remaining" in page
    assert guest.json_request(MEMBERS)[1]["tickets"][0]["admitted"] == 4

    refund = {"payment_intent": confirmation["payment_intent"], "refunded": True}
    assert stripe(guest, "charge.refunded", refund)[0] == 200
    assert guest.json_request(MEMBERS)[1]["tickets"] == []
    assert "This pass is unavailable for entry." in host.form(host.page(), "find-pass", pass_code=code)

    hold = {**booking, "request": str(uuid4())}
    status, expired_checkout = action("checkout", **hold)
    assert status == 200
    _, expiring_order = provider_calls(workspace, "checkout")[-1]
    expired = {
        "id": expired_checkout["checkoutUrl"].rsplit("/", 1)[-1],
        "metadata": {"order_id": expiring_order}, "client_reference_id": expiring_order,
    }
    assert stripe(guest, "checkout.session.expired", expired)[0] == 200
    assert action("checkout", **hold)[0] == 409
    assert guest.json_request(MEMBERS)[1]["screenings"][0]["remaining"] == 5

    status, state = action("save-profile", name="Asha", countries=["India"], genres=["Drama"], marketing=False)
    assert status == 200 and state["member"]["marketing"] is False
    assert PHONE not in host.request("loader.php?marketing=1").decode()
    assert action("signout")[1]["member"] is None
    print("Fixture SMS sign-in, concession checkout, payment, group admission and opt-out passed")
