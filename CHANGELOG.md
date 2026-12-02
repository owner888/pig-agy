# Changelog

## Unreleased

### Added

- Experimental ACP transport on pig's asynchronous stdio implementation and `/agy doctor` for handshake diagnostics.
- Session-scoped authenticated MCP tool-bridge prototype with live allowlist checks and host permission hooks. Offline subprocess and session-gate tests; no live provider registration until native tool restrictions are verified.
- Experimental Provider adapter parks MCP requests across normal pig tool-use responses, returning the matching tool result into the same ACP prompt. Tests cover native Agent Loop recording, permission rejections, cancellation and authentication without consumer OAuth fallback.
- Real CLI 1.5.22 ACP initialization verified; empty session creation requires authentication. `/agy doctor session` reports this separately without a model prompt.
- Manual live MCP echo probe and optional one-time ACP permission callback. Verified on official CLI 1.5.22: after one-time operator approval, the real model invoked exactly one host tool through pig's permission hook and returned its unpredictable verification value.
