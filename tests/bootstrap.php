<?php

declare(strict_types=1);

$pig = getenv('PIG_DIR') ?: dirname(__DIR__, 2) . '/pig';
require $pig . '/vendor/autoload.php';
require_once __DIR__ . '/../src/AcpClient.php';
require_once __DIR__ . '/../src/ToolBridge.php';
require_once __DIR__ . '/../src/BridgeServer.php';
require_once __DIR__ . '/../src/AcpSegment.php';
require_once __DIR__ . '/../src/AcpPrompt.php';
require_once __DIR__ . '/../src/AcpTurn.php';
require_once __DIR__ . '/../src/AcpProvider.php';
require_once __DIR__ . '/../src/ProbePermission.php';
require_once __DIR__ . '/../src/AcpContextUsage.php';
require_once __DIR__ . '/../src/AgyUsage.php';
require_once __DIR__ . '/../src/AcpTranscript.php';
require_once __DIR__ . '/../src/AcpTranscriptRenderer.php';
require_once __DIR__ . '/../src/AcpBinding.php';
require_once __DIR__ . '/../src/AcpAgent.php';
require_once __DIR__ . '/../src/AcpInputRouter.php';
