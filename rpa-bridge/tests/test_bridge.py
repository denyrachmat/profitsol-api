from fastapi.testclient import TestClient

from app.handlers import register_handler, unregister_handler
from app.main import create_app
from app.security import build_callback_headers, sign_payload, verify_key
from tests.conftest import make_settings, wait_for_run


def test_health_lists_registered_handlers(tmp_path):
    register_handler("health_bot", lambda payload: {"ok": True})
    try:
        app = create_app(make_settings(tmp_path))
        with TestClient(app) as client:
            response = client.get("/health")
            assert response.status_code == 200
            body = response.json()
            assert body["status"] == "ok"
            assert body["bridge_port"] == 5000
            assert "health_bot" in body["handlers"]
    finally:
        unregister_handler("health_bot")


def test_run_robot_requires_key_when_configured(tmp_path):
    app = create_app(make_settings(tmp_path, bridge_key="secret-key"))
    with TestClient(app) as client:
        response = client.post("/run-robot", json={"params": {"id": 10}})
        assert response.status_code == 401

        bad = client.post(
            "/run-robot",
            json={"params": {"id": 10}},
            headers={"X-RPA-Key": "wrong"},
        )
        assert bad.status_code == 401


def test_run_robot_accepts_and_runs_handler(tmp_path):
    register_handler("test_robot", lambda payload: {"echo": payload.get("params")})
    try:
        app = create_app(make_settings(tmp_path, bridge_key="secret-key"))
        with TestClient(app) as client:
            response = client.post(
                "/run-robot",
                json={"params": {"id": 101, "name": "PO-1"}},
                headers={
                    "X-RPA-Key": "secret-key",
                    "X-RPA-Job-Id": "101",
                    "X-RPA-Attempt": "1",
                    "X-RPA-Robot": "test_robot",
                },
            )
            assert response.status_code == 202
            body = response.json()
            assert body["accepted"] is True
            assert body["job_id"] == "101"
            assert body["run_id"]

            run = wait_for_run(client, body["run_id"])
            assert run["status"] == "success"
            assert run["result"] == {"echo": {"id": 101, "name": "PO-1"}}
            assert run["attempt"] == 1
    finally:
        unregister_handler("test_robot")


def test_unknown_handler_marks_run_failed(tmp_path):
    register_handler("other_robot", lambda payload: {"ok": True})
    try:
        app = create_app(make_settings(tmp_path, bridge_key=""))
        with TestClient(app) as client:
            response = client.post(
                "/run-robot",
                json={"params": {"id": 202}},
                headers={"X-RPA-Robot": "does_not_exist"},
            )
            assert response.status_code == 202
            run = wait_for_run(client, response.json()["run_id"])
            assert run["status"] == "failed"
            assert "Unknown RPA handler" in run["error"]
    finally:
        unregister_handler("other_robot")


def test_run_robot_validates_job_id(tmp_path):
    app = create_app(make_settings(tmp_path, bridge_key=""))
    with TestClient(app) as client:
        response = client.post("/run-robot", json={"params": {}})
        assert response.status_code == 422


def test_security_helpers():
    assert verify_key("abc", "abc") is True
    assert verify_key("abc", "") is True
    assert verify_key("abc", "xyz") is False
    assert verify_key("", "abc") is False

    payload = b'{"status":"success"}'
    headers = build_callback_headers("callback-key", payload)
    assert headers["X-RPA-Key"] == "callback-key"
    assert headers["X-RPA-Timestamp"].isdigit()
    assert (
        headers["X-RPA-Signature"]
        == sign_payload("callback-key", headers["X-RPA-Timestamp"], payload)
    )
