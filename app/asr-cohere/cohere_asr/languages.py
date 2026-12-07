"""Canonical 14-language mapping for Cohere Transcribe 2."""

from __future__ import annotations

COHERE_LANGUAGES: dict[str, str] = {
    "eng": "en",
    "fra": "fr",
    "deu": "de",
    "ita": "it",
    "spa": "es",
    "por": "pt",
    "ell": "el",
    "nld": "nl",
    "pol": "pl",
    "cmn": "zh",
    "jpn": "ja",
    "kor": "ko",
    "vie": "vi",
    "ara": "ar",
}

ISO1_TO_CATALOG: dict[str, str] = {
    **{iso1: iso3 for iso3, iso1 in COHERE_LANGUAGES.items()},
    "zh-cn": "cmn",
    "zh-tw": "cmn",
    "zho": "cmn",
    "chinese": "cmn",
}


def is_supported_language(language_code: str | None) -> bool:
    """Return True for 'auto', None, or any of Cohere's 14 supported languages."""
    if language_code is None or language_code.strip() in ("", "auto"):
        return True
    normalized = language_code.strip().lower()
    return normalized in COHERE_LANGUAGES or normalized in ISO1_TO_CATALOG


def to_cohere_language(language_code: str | None) -> str | None:
    """Map catalog ISO-639-3 (or ISO-639-1) code to Cohere's 2-letter code, or None for auto."""
    if language_code is None:
        return None
    normalized = language_code.strip().lower()
    if normalized in ("", "auto"):
        return None
    if normalized in COHERE_LANGUAGES:
        return COHERE_LANGUAGES[normalized]
    if normalized in ISO1_TO_CATALOG:
        return COHERE_LANGUAGES[ISO1_TO_CATALOG[normalized]]
    raise ValueError(f"Unsupported Cohere language code: {language_code}")


def to_catalog_language(language_code: str | None) -> str:
    """Normalize a provider-detected language code back to the 3-letter catalog code."""
    if not language_code:
        return "eng"
    normalized = language_code.strip().lower()
    if normalized in COHERE_LANGUAGES:
        return normalized
    return ISO1_TO_CATALOG.get(normalized, "eng")
