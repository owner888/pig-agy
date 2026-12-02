# pig-agy（实验性）

使用纯 PHP 将 Google 官方 Antigravity CLI 接入 pig。ACP 传输 Agent 事件，本地 MCP 桥负责将选定工具交回所属 pig 会话执行，而不再实现一套工具执行器。不管理 Google 凭证，不调用 Google 内部 API。

[English](README.md)

## 当前阶段

当前是协议和工具桥原型，**尚未注册可选择的模型 Provider**。不会自动启动 agy 或发送模型提示词。必须先在真实 CLI 上验证 agy 原生工具无法绕过 pig 的权限检查（包括 pig 禁用所有工具的情况），才会开放 Provider。不要用当前原型在工作仓库中运行真实 Agent。

- 复用 pig 的异步 JSON-RPC stdio 传输实现 ACP。
- 临时本地回环 HTTP MCP 服务需要认证，仅发布明确允许且处于激活状态的工具，调用时再次校验。
- 会话适配器使用 `ExtensionContext::executeTool()`，保留 pig 参数校验和 `tool_call` Hooks。该路径暂时不记录原生工具卡片或 tool-use 消息。
- 仅返回模型可见的文本和图片，不发送 UI 细节或仅供程序访问的结构化结果。
- 原型取消 ACP 权限请求，不自动批准。这**不代表**所有 agy 原生工具已受限制。

## 本地诊断

按照 [Google 官方说明](https://antigravity.google/download/) 安装 CLI，必要时在官方界面登录。从当前目录加载扩展：

```sh
pig --extension ./extensions/pig-agy.php
```

执行 `/agy doctor` 检查 ACP 初始化握手和 CLI 声明的 HTTP MCP 支持情况。可通过 `AGY_BIN` 指定 CLI 路径，否则从 `PATH` 查找。扩展不读取 Google 账号信息。诊断不创建模型会话、不提交提示词。

## 离线测试

相邻目录有包含开发依赖的 pig 源码时执行：

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/BridgeTest.php
```

可用 `PIG_DIR` 指定其他 pig 源码目录。测试启动真实 PHP 模拟 ACP 子进程，连接本地 MCP 桥，发现并执行模拟 echo 工具，返回文本事件。另测试真实 pig 工具权限检查、禁用工具、非法参数、无认证请求、超时、取消及进程退出。不需要账号或模型请求。

## 开放 Provider 前

先用官方 CLI 在临时工作区验证原生工具限制，再实现正常 Provider 流式输出、工具调用记录、会话隔离与取消、上下文和模型发现、Skills，并验证 codemode 与其他启用的扩展工具。工具桥不得绕开 pig 设置、权限或 Google 服务限制。

参考：[Antigravity ACP](https://antigravity.google/docs/cli/acp/)、[ACP 会话协议](https://agentclientprotocol.com/protocol/session-setup)、[Antigravity MCP](https://antigravity.google/docs/mcp/)。
