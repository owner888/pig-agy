<?php

declare(strict_types=1);

$pig = getenv('PIG_DIR') ?: dirname(__DIR__, 2) . '/pig';
require $pig . '/vendor/autoload.php';
require_once __DIR__ . '/../src/AcpClient.php';
require_once __DIR__ . '/../src/ToolBridge.php';
require_once __DIR__ . '/../src/BridgeServer.php';
