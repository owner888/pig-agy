# Changelog

## Unreleased

### Added

- Experimental ACP transport on pig's asynchronous stdio implementation and `/agy doctor` for handshake diagnostics.
- Session-scoped authenticated MCP tool-bridge prototype with live allowlist checks and host permission hooks. Offline subprocess and session-gate tests; no live provider registration until native tool restrictions are verified.
- Experimental Provider adapter parks MCP requests across normal pig tool-use responses, returning the matching tool result into the same ACP prompt. Tests cover native Agent Loop recording, permission rejections, cancellation and authentication without consumer OAuth fallback.
- Real CLI 1.5.22 ACP initialization verified; empty session creation requires authentication. `/agy doctor session` reports this separately without a model prompt.
- Manual live MCP echo probe and optional one-time ACP permission callback. Verified on official CLI 1.5.22: after one-time operator approval, the real model invoked exactly one host tool through pig's permission hook and returned its unpredictable verification value.
- Experimental `/agy chat` and `/agy close`: retain the official ACP conversation, display streamed text, and expose only active direct read/find/grep tools with explicitly scoped session grants and one-time ACP approval deduplication. Pig hooks still run. Do not expose model-only codemode or write/shell tools; keep native agy permissions distinct. Interactive read verified by the developer in a live terminal.
- `/agy model` and `/agy thinking` select only options advertised by the official ACP session, preserving its conversation and refreshing dependent options. Real CLI 1.5.22 configuration discovery and `session/set_config_option` response verified without a model prompt.
