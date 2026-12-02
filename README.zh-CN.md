# pig-agy（实验性）

使用纯 PHP 将 Google 官方 Antigravity CLI 接入 pig。ACP 传输 Agent 事件，本地 MCP 桥将选定工具交回所属 pig 会话执行，而不再实现一套工具执行器。不处理 Google Token，不调用 Google 内部 API。

[English](README.md)

## 当前阶段

当前包含实验性交互式 ACP Agent 模式及经过离线测试的 `StreamApi` Provider 适配器，**尚未注册可选择的模型 Provider**。Agent 模式仅在操作者执行 `/agy chat`、`/agy model` 或 `/agy thinking` 并确认新会话时启动 agy。Provider 仍须先验证真实 agy 原生工具权限限制（包括 pig 禁用所有工具的情况），才会开放注册。

- 复用 pig 的异步 JSON-RPC stdio 传输实现 ACP。
- 临时本地回环 HTTP MCP 服务需要认证，仅发布当前允许的工具，调用时再次校验可用性。
- Provider 挂起 MCP 调用，输出正常的 pig `ToolCall`，再使用匹配的 `ToolResultMessage` 恢复原 ACP 请求。Agent Loop 正常记录工具卡片并应用权限 Hooks；不会在 pig 中重复执行 ACP 原生工具通知。
- Provider 适配器支持流式文本、思考内容、图片输入能力检查及明确的取消操作。API 认证原型在每个新用户轮次中重放可见历史。独立的交互式 Agent 模式保留跨轮次的原生 ACP 会话，并使用其声明的模型和思考等级选项；Provider 的模型发现和精确用量统计仍待实现。暂不支持并行 MCP 调用。
- 仅返回模型可见的文本和图片，不发送 UI 细节或仅供程序访问的结构化结果。
- ACP 权限请求默认取消。显式 UI 回调只能选择服务端提供的一次性选项，不允许持久批准。这**不代表**所有 agy 原生工具已受限制。

## Google 服务边界

现行 [Antigravity 服务条款第 6 节](https://antigravity.google/terms)及 [FAQ](https://antigravity.google/docs/faq) 允许通过受支持的接口运行未经修改的 Agent，包括 ACP UI、Headless 委托及标准 MCP 工具；禁止将其变成外部 Agent Loop 的裸模型代理。因此 Provider 原型要求明确使用 `gemini-api-key` 或 `agent-platform` 认证，不会回退到缓存的个人 OAuth。另见 [Google 对 Provider 型集成的说明](https://github.com/google-antigravity/antigravity-cli/issues/1701)。订阅 Agent 模式保留 Antigravity 的实际 Agent 角色、原生会话历史及权限，而非替换其系统身份或当作推理后端。

## 交互式 Agent 模式

加载扩展后，在受信任的交互式 pig 项目中运行：

```text
/agy model
/agy thinking
/agy chat 使用 pig 的 read 工具读取 README.md 并总结。
/agy chat 继续介绍其中的功能。
/agy close
```

不带提示词的 `/agy chat` 会打开编辑器。每次请求只将用户原始消息发送给同一个官方 ACP 会话，不重放 pig 系统提示词或历史，不调用 pig 模型。扩展提供实时回复预览及最终答案展示；ACP 历史由官方 CLI 保存。关闭、切换或重新加载 pig 会话时，会关闭子进程及工具桥。开始普通 pig 模型轮次时，将取消运行中的 ACP 轮次。

当前仅发布已激活的直接调用工具 `read`、`find` 和 `grep`。首次启动对话框明确授权本次 ACP 会话读取本地项目中当前启用的内置只读工具；先解析实际路径再检查范围，项目外路径、指向项目外的符号链接、后续激活的工具、自定义替代工具及远程工具操作不属于该授权。已经在 ACP 中明确批准的相同 MCP 工具及参数不再重复弹出宿主确认，单次授权使用后失效。其他调用仍需宿主单独审核。每次宿主调用始终经过 pig 现有工具执行流程及权限 Hooks。ACP 自身权限请求仍需明确选择一次性授权，菜单默认选择 Reject。不导出写入、Shell 或 `model-only` 工具。尤其 `codemode` 在 pig 中明确标记为 `model-only`，不能通过 `executeTool()` 调用；需要受支持的宿主接口后才能提供。

agy 通过 `--sandbox` 在临时工作区运行，仍使用自身原生权限（包括既有授权）。agy 原生操作**不经过 pig 权限 Hook**，临时工作区不保证原生操作不能访问其他已获授权的路径。首次会话确认会明确说明这一区别。拒绝无交互界面、不受信任或隐私模式的 pig 会话。操作者未切换模型时使用 CLI 当前的模型选择。

`/agy model` 和 `/agy thinking` 使用官方 ACP 会话的 `configOptions` 打开选择菜单，也可以指定服务端声明的准确 ID，例如 `/agy model <id>` 或 `/agy thinking <level>`。选择只修改所请求的 ACP 会话配置，不发送模型提示词；切换模型后使用服务端返回的新思考等级选项，不可用值会在本地拒绝。保留现有 ACP 会话历史。如果会话尚未创建，首次选择将打开与 chat 相同的已获授权会话。

对于普通 ACP MCP 权限提示，可通过 Antigravity 官方 `/permissions` 工具规则配置，例如 `mcp(pig-tools/read)`、`mcp(pig-tools/find)`、`mcp(pig-tools/grep)`。扩展不会修改 CLI 的权限设置，也不会覆盖必须确认的请求。ACP 会话关闭后，项目只读授权失效。

## 本地诊断

按照 [Google 官方说明](https://antigravity.google/download/) 安装 CLI，必要时在官方界面登录。从当前目录加载扩展：

```sh
pig --extension ./extensions/pig-agy.php
```

- `/agy doctor`：检查 ACP 初始化握手、服务端版本及声明的 HTTP MCP、系统提示词追加能力。
- `/agy doctor session`：进一步尝试创建未注入任何 MCP 工具的空 ACP 会话来检查认证，支持关闭会话时会关闭。两个命令均不提交模型提示词。

可通过 `AGY_BIN` 指定 CLI 路径，否则从 `PATH` 查找。扩展不读取账号信息。使用隔离环境实际测试官方 CLI 1.5.22，确认支持 ACP v1、HTTP MCP、图片提示词以及系统提示词追加；未登录情况下 `session/new` 返回 `Authentication required`；完成官方登录后，创建及关闭会话均成功。诊断命令本身不发送模型提示词。

## 手动真实工具验证

在官方 CLI 登录后，从交互式终端执行：

```sh
php scripts/probe-tool.php --live
```

该命令在临时工作区提交一次官方 ACP 提示词，仅暴露合成 echo 工具。工具返回模型事先不知道的本地随机值；成功需要 pig 权限 Hook 调用一次、工具执行一次，且最终回复与随机值完全匹配。如果 ACP 请求权限，操作者必须输入 `y` 明确批准本次调用。拒绝其他操作、非交互式运行、额外权限请求和持久批准。不自动重试，不在 CI 中运行。

真实 CLI 1.5.22 验证已到达 MCP echo 工具的 ACP 确认阶段。前几次请求在宿主工具执行前被取消。通过权限协议检查确认真实显示标题为 `Run mcp_pig-tools_pig_echo_probe`、`kind: other`，且 `rawInput.text` 为预期参数；手动确认机制现已精确匹配该动作。`--inspect-permission` 提交一次真实提示词、取消所有权限并阻止宿主工具执行，只报告协议字段。随后在 1.5.22 上，操作者明确批准一次 ACP 权限请求，真实链路验证成功：权限请求一次、pig 权限 Hook 调用一次、工具执行一次、模型准确返回随机验证字符串，最终状态为 `end_turn`。

## 离线测试

相邻目录有包含开发依赖的 pig 源码时执行：

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/BridgeTest.php tests/ProviderTest.php tests/AgentModeTest.php
```

可用 `PIG_DIR` 指定其他 pig 源码目录。测试启动真实 PHP 模拟 ACP 子进程，连接本地 MCP 桥，发现并执行模拟 echo 工具，返回文本和思考事件。Provider 测试使用真实 pig Agent Loop 及 `tool_call` 权限 Hook。另测试禁用工具、非法参数、无认证请求、工具结果不匹配、取消、进程退出，以及明确使用 API 认证且不回退个人 OAuth。Agent 模式测试使用临时项目中的真实 pig 读取及搜索工具，验证同一 ACP 会话的多轮提示、动态模型及思考等级选择和更新、范围授权、单次授权凭证、项目外及符号链接的拒绝、宿主 Hooks 和动态禁用工具；未安装 fd/rg 时验证原工具的正常缺失依赖错误。不需要账号或模型请求。

## 开放 Provider 前

已登录 CLI 上的 ACP/MCP 合成工具完整链路已验证通过，范围授权及去重修改后，开发者另开终端实际验证了交互式 `/agy chat` 使用 pig read 工具。原生工具权限边界及其他宿主工具仍需单独进行真实验证。API 认证 Provider 还需实现模型发现、精确用量统计及 codemode 等其他启用工具的端到端验证。订阅 ACP 客户端必须保留 Antigravity 的 Agent Loop 和受支持的权限语义，两种接入均不得绕过 pig 权限或 Google 服务限制。

参考：[Antigravity ACP](https://antigravity.google/docs/cli/acp/)、[ACP 会话协议](https://agentclientprotocol.com/protocol/session-setup)、[Antigravity MCP](https://antigravity.google/docs/mcp/)。
