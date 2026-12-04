# pig-agy（实验性）

使用纯 PHP，通过 ACP 将官方 Antigravity CLI 接入 pig。它是独立的外部 Agent，而不是模型 Provider。本扩展不处理 Google Token，也不调用内部 API。

[English](README.md)

## 当前开发范围

此工作区要求使用当前 pig 扩展 API，包括只读会话管理器与外部会话绑定的显式持久化。原生 ACP 会话已恢复使用，不再需要暴露可修改的 `AgentSession`。

- 经用户确认后，在独立临时工作区启动或恢复原生 ACP 会话。
- 通过 `/model`、Web 模型选择器和 `/agy` 命令选择官方 Agent 的模型和思考等级。
- 流式显示回复及仅用于展示的原生事件，保留本地展示历史，支持取消及恢复同一会话。
- 官方 Agent 保持自身沙箱。pig 不修改其原生权限模式。本集成逐个展示 ACP 权限请求，默认选项为拒绝；取消或参数不完整时拒绝。
- **本次迁移暂不支持 pig 宿主工具、MCP 桥和按需读取 Skill 文件。** 不会自动将 pig 的工具目录、项目文件、系统提示词或历史发给外部 Agent。可选项目上下文须在下一次连接前审核并明确确认。历史工具卡片仍从已保存的展示记录渲染，不会重复执行工具。

这是开发中的迁移版本，尚未打 Tag 发布。此前宿主路径的测试夹具仍保留用于参考，不属于当前原生会话回归测试集合。

## 服务边界

使用官方 CLI 时遵循 [Antigravity 服务条款](https://antigravity.google/terms) 与 [FAQ](https://antigravity.google/docs/faq)。本集成保留原生 Agent 和会话，不把它作为原始模型代理。直接访问 Gemini API 时使用 pig 现有 Google Provider。

## 从本地工作区运行

安装官方 [Antigravity CLI](https://antigravity.google/download/) 并在其自身界面登录。使用与本扩展匹配的当前 pig 工作区：

```sh
pig --extension ./extensions/pig-agy.php
```

可通过 `AGY_BIN` 指定官方可执行文件，否则从 `PATH` 查找 `agy`。加载扩展不会发起真实账号或模型请求。

## 交互式 Agent

在 `/model` 或 Web 模型选择器中选择 `agy/<model-id>`，或使用：

```text
/agy model
/agy thinking
/agy chat [prompt]
/agy cancel
/agy usage
/agy close
```

首次选择模型或聊天都需要明确的启动确认。包含思考等级的模型 ID 会选择服务端公布的两个配置项。调整模型和思考等级不会发起模型提示词。原生执行模式由官方 Agent 控制，不由 pig 修改。

`/agy on` 选择输入路由，`/agy off` 仅可在外部会话尚未建立归属时恢复普通 pig。一旦 ACP 会话创建，pig 会话仍为 Antigravity 专属；使用 `/new` 开启普通 pig 会话。启动或恢复失败不会回退到 pig 模型。仅转发用户原始输入和服务端支持的图片附件。ACP 消息在 pig 中仅用于展示，不进入其他模型的上下文。

按正常中断键（默认 Esc）或 Web Stop 控件取消。已确认的取消保留部分回复。五秒内未收到取消确认则断开连接，保留绑定供后续明确恢复。不自动重试请求。

## 恢复和删除

`pig -r` 可以重新打开拥有持久化 ACP 绑定的 pig 会话。下一次明确操作需用户确认后恢复匹配的远端会话；拒绝时不会静默创建其他会话。`/agy close` 忘记远端绑定，但不清除专属归属；下一次确认输入会新建会话。临时工作区不是持久化项目存储。无持久化会话及隐私会话不能启动本集成。

通过 pig 的正常会话删除流程删除专属会话时，会调用现有关联清理处理器。仅校验确切所属会话及保存的远端 ID 后清理，失败则保留本地会话以便重试。即使本地 JSONL 进入废纸篓，外部删除也可能永久生效。测试不执行真实删除。

## 审核项目上下文

打开 ACP 连接前，使用 `/agy context` 生成草稿，仅包含已加载的可信项目规则（项目目录或其 Git 根目录内）。全局规则、无关祖先目录和超预算内容均被排除。审核或编辑确切文本，再明确批准；下一次确认启动时，仅在官方 Agent 公布追加能力的情况下追加该文本。若不支持追加，则在发送文本前拒绝启动。审核内容只在当前 pig 会话的内存中保存，连接后消耗；`/agy context clear`、关闭、重载或会话替换都会清除它。

`/agy skills` 在本地列出可见 Skill 的名称及简介，不读取文件，也不发送给 Agent。需要时可手动把相关内容加入审核草稿。

## 任务交接

在普通 pig 会话中，`/agy handoff` 让当前选择的 pig 模型根据有效对话生成简明任务总结。先审核、编辑草稿，再明确确认发送审核后的内容；取消不会向 ACP 发送消息。这不是系统提示词或历史记录的重放。

## 用量和诊断

`/agy usage` 按需查询官方 CLI 额度，也通过 `/usage` 和 Web 用量面板展示。ACP 上下文用量仅在服务端报告时显示，不估算未知额度或重置时间。

`/agy doctor` 初始化官方协议并报告能力。`/agy doctor session` 执行现有的显式空会话诊断，不发模型提示词或宿主工具。这些属于手动操作，不在 CI 中运行。

## 离线测试

相邻目录的 pig 工作区安装开发依赖后执行：

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/NativeAgentTest.php tests/InputRouterTest.php tests/HandoffTest.php tests/DeletionTest.php tests/TranscriptTest.php tests/ModelsTest.php tests/UsageTest.php tests/CommandTest.php tests/CancellationTest.php tests/ResumeTest.php tests/ProjectContextTest.php
```

若 pig 工作区在其他位置，可设置 `PIG_DIR`。原生夹具拒绝宿主工具目录和非预期上下文，验证临时工作区和会话身份，并测试模型和思考等级选择、展示记录、明确拒绝权限请求、取消、恢复及审核上下文的批准与拒绝。不使用真实账号、模型或 CLI。

`AgentModeTest`、`BridgeTest`、此前宿主夹具和手动宿主探测属于原有宿主工具功能；当前迁移的扩展未接入该功能，这些不属于本测试集合。
