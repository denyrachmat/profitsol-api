from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_file=".env",
        env_file_encoding="utf-8",
        extra="ignore",
    )

    # Bridge server
    bridge_host: str = "0.0.0.0"
    bridge_port: int = 5000
    bridge_key: str = ""

    # Handler execution
    default_handler: str = ""
    handler_timeout_seconds: float = 300.0
    max_workers: int = 2
    run_store_path: str = "runs.sqlite3"

    # Laravel callback
    laravel_base_url: str = ""
    callback_path: str = "/api/rpa/rpaHist/{job_id}/callback"
    callback_key: str = ""
    callback_timeout_seconds: float = 10.0
    callback_max_attempts: int = 3
    callback_backoff_seconds: float = 2.0

    log_level: str = "INFO"


def get_settings() -> Settings:
    return Settings()
