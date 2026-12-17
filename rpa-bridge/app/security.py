import hashlib
import hmac
import time


def verify_key(provided: str, expected: str) -> bool:
    if not expected:
        return True
    if not provided:
        return False
    return hmac.compare_digest(provided, expected)


def sign_payload(key: str, timestamp: str, payload: bytes) -> str:
    return hmac.new(
        key.encode("utf-8"),
        timestamp.encode("utf-8") + b"." + payload,
        hashlib.sha256,
    ).hexdigest()


def build_callback_headers(key: str, payload: bytes) -> dict[str, str]:
    headers = {
        "Content-Type": "application/json",
        "Accept": "application/json",
    }
    if key:
        timestamp = str(int(time.time()))
        headers["X-RPA-Timestamp"] = timestamp
        headers["X-RPA-Signature"] = sign_payload(key, timestamp, payload)
        headers["X-RPA-Key"] = key
    return headers
