"""Fast local morphological tokenization and deterministic romanization."""

from __future__ import annotations

import importlib.util
import re
from typing import Any

_NON_SPACE_CHAR_RE = re.compile(
    r"[\u3040-\u309F\u30A0-\u30FF\u4E00-\u9FFF\u3400-\u4DBF\u0E00-\u0E7F\u0E80-\u0EFF]"
)
_LEXICAL_WORD_RE = re.compile(r"[^\s\W_]+(?:['’-][^\s\W_]+)*", re.UNICODE)

_tagger: Any = None
_cutlet: Any = None
_pypinyin_lazy: Any = None
_pypinyin_style: Any = None
_jieba: Any = None
_thai_tokenize: Any = None


def _load_japanese() -> tuple[Any, Any]:
    global _tagger, _cutlet
    if _tagger is None and importlib.util.find_spec("fugashi") is not None:
        import fugashi

        _tagger = fugashi.Tagger()
    if _cutlet is None and importlib.util.find_spec("cutlet") is not None:
        import cutlet

        _cutlet = cutlet.Cutlet()
        _cutlet.use_foreign_spelling = False
    return _tagger, _cutlet


def _load_mandarin() -> tuple[Any, Any, Any]:
    global _jieba, _pypinyin_lazy, _pypinyin_style
    if _jieba is None and importlib.util.find_spec("jieba") is not None:
        import jieba

        _jieba = jieba
    if _pypinyin_lazy is None and importlib.util.find_spec("pypinyin") is not None:
        from pypinyin import Style, lazy_pinyin

        _pypinyin_lazy = lazy_pinyin
        _pypinyin_style = Style
    return _jieba, _pypinyin_lazy, _pypinyin_style


def _load_thai() -> Any:
    global _thai_tokenize
    if _thai_tokenize is None and importlib.util.find_spec("pythainlp") is not None:
        from pythainlp.tokenize import word_tokenize

        _thai_tokenize = word_tokenize
    return _thai_tokenize


def _has_lexical(text: str) -> bool:
    return any(ch.isalnum() for ch in text)


def tokenize_text(text: str, language: str) -> list[str]:
    """Return lossless lexical tokens covering all letters and numbers in text."""
    lang = language.strip().lower()

    if lang == "jpn":
        tagger, _ = _load_japanese()
        if tagger is not None:
            tokens = [word.surface for word in tagger(text) if _has_lexical(word.surface)]
            if tokens:
                return tokens

    if lang in ("cmn", "yue"):
        jieba, _, _ = _load_mandarin()
        if jieba is not None:
            tokens = [tok for tok in jieba.lcut(text) if _has_lexical(tok)]
            if tokens:
                return tokens

    if lang == "tha":
        thai_tok = _load_thai()
        if thai_tok is not None:
            tokens = [tok for tok in thai_tok(text, engine="newmm") if _has_lexical(tok)]
            if tokens:
                return tokens

    # Fallback: extract contiguous alphanumeric spans or individual CJK/Thai characters.
    tokens: list[str] = []
    for match in _LEXICAL_WORD_RE.finditer(text):
        piece = match.group(0)
        if _NON_SPACE_CHAR_RE.search(piece):
            for ch in piece:
                if _has_lexical(ch):
                    tokens.append(ch)
        elif _has_lexical(piece):
            tokens.append(piece)
    return tokens or [text]


def romanize_text(text: str, language: str) -> str | None:
    """Return deterministic local romanization when a reliable transliterator is installed."""
    lang = language.strip().lower()
    if lang == "jpn":
        _, cutlet_conv = _load_japanese()
        if cutlet_conv is not None:
            out = str(cutlet_conv.romaji(text)).strip()
            return out or None
    if lang == "cmn":
        _, lazy_pinyin, style = _load_mandarin()
        if lazy_pinyin is not None and style is not None:
            out = " ".join(lazy_pinyin(text, style=style.TONE)).strip()
            return out or None
    return None


def prepare_cues(
    cues: list[dict[str, Any]],
    source_language: str,
    include_romanization: bool,
) -> list[dict[str, Any]]:
    """Tokenize and optionally romanize cues deterministically in-process."""
    prepared: list[dict[str, Any]] = []
    for cue in cues:
        raw_text = cue.get("sourceText")
        if raw_text is None:
            raw_text = cue.get("text", "")
        source_text = str(raw_text)
        raw_tokens = tokenize_text(source_text, source_language)
        tokens: list[dict[str, Any]] = []
        for idx, tok in enumerate(raw_tokens):
            token_entry: dict[str, Any] = {"index": idx, "text": tok}
            if include_romanization:
                reading = romanize_text(tok, source_language)
                if reading:
                    token_entry["romanization"] = reading
            tokens.append(token_entry)

        entry: dict[str, Any] = {
            "cueId": cue.get("cueId"),
            "index": cue.get("index"),
            "tokens": tokens,
        }
        if include_romanization:
            cue_reading = romanize_text(source_text, source_language)
            if cue_reading:
                entry["romanization"] = cue_reading
        prepared.append(entry)
    return prepared
