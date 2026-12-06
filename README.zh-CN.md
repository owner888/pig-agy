# pig-agy（实验性）

使用纯 PHP，通过 ACP 将官方 Antigravity CLI 接入 pig。它是独立的外部 Agent，而不是模型 Provider。本扩展不处理 Google Token，也不调用内部 API。

[English](README.md)

## 当前开发范围

要求 pig 2.0.68 或更新版本的扩展 API，包括只读会话管理器与外部会话绑定的显式持久化。原生 ACP 会话已恢复使用，不再需要暴露可修改的 `AgentSession`。

- 经用户确认后，在独立临时工作区启动或恢复原生 ACP 会话。
- 通过 `/model`、Web 模型选择器和 `/agy` 命令选择官方 Agent 的模型和思考等级。
- 流式显示回复及实时原生工具卡片，保留本地展示历史，支持取消及恢复同一会话。
- **pig 宿主工具通过会话级 HTTP MCP 桥提供给 Agent。** 桥是带每次会话独立 Bearer 令牌的 loopback 端点，随 ACP 连接启动和关闭。它向 Agent 开放完整的 pig 编码工具集（`read`、`edit`、`write`、`bash`、`read_skill`，安装了 pig-fff 时使用 `fffind`/`ffgrep`，否则回退到内置 `find`/`grep`），并**仅对这个 ACP 会话**默认提供 `codemode`；普通 pig 会话仍保持自己的工具暴露设置，显式写 `toolExposure.codemode: hidden` 同样会关闭。ACP 会话关闭时会恢复该 pig 会话原有的工具装载。所有调用都走 pig 自己的 `AgentSession::executeTool()`：参数校验、`tool_call` 钩子和 codemode 沙箱仍然生效；缓存过的工具列表也不能授权已被禁用的工具。
- 所有确认默认都交给用户审核：会话启动、每次 pig 宿主工具调用、每个 ACP 权限请求（服务器提供 `allow_always` 时它排在第一位）。用户可在自己的全局设置里让它们自动回答：`agy.skipPermissions` 加上官方 `--dangerously-skip-permissions`（沙箱保留）、`agy.skipHostReview` 跳过 pig 的逐次宿主确认、`agy.skipStartupApproval` 跳过会话启动确认。这些设置只读用户自己的全局文件，绝不读取项目文件。
- 不向 Agent 会话复制任何静态项目上下文。Antigravity 在临时工作区内运行，按需通过宿主读取与搜索工具访问 pig 的真实项目文件，在项目读授权和 pig 自身钩子下执行；pig 的系统提示词、会话历史和工具结果不会自动发送。

## 服务边界

使用官方 CLI 时遵循 [Antigravity 服务条款](https://antigravity.google/terms) 与 [FAQ](https://antigravity.google/docs/faq)。本集成保留原生 Agent 和会话，不把它作为原始模型代理。直接访问 Gemini API 时使用 pig 现有 Google Provider。

## 从本地工作区运行

安装官方 [Antigravity CLI](https://antigravity.google/download/) 并在其自身界面登录。使用支持上游消息对象、注册选项、渲染上下文与资源元数据 API 的 pig 2.0.68 或更新版本：

```sh
pig --extension ./extensions/pig-agy.php
```

可通过 `AGY_BIN` 指定官方可执行文件，否则从 `PATH` 查找 `agy`。加载扩展不会启动 ACP 或发送模型提示词。首次没有已保存目录的正常可信联网交互会话，会在后台运行官方只读 `agy models` 命令。

## 交互式 Agent

在 `/model` 或 Web 模型选择器中选择 `agy/<model-id>`，或使用：

```text
/agy model
/agy models refresh
/agy thinking
/agy chat [prompt]
/agy cancel
/agy compact
/agy usage
/agy close
```

首次选择模型或聊天都需要明确的启动确认。模型选择器列出基础模型 ID；使用 `/thinking` 或 Web 思考下拉框选择当前 ACP 会话实际公布的档位，`/agy thinking` 仍可使用。当 ACP 支持相应基础模型和档位时，也接受旧版包含档位的显式模型 ID。调整模型和思考等级不会发起模型提示词。新建会话时若官方服务器公布 `auto` 模式，会请求该模式；恢复时保留已保存的原生模式。pig 不会伪造服务器未提供的权限选项。用户在全局设置中开启 `agy.skipPermissions` 时会加上官方 `--dangerously-skip-permissions`，`--sandbox` 始终保留。

成功获取的目录保存在 pig agent 目录下的 `agy-models.json`（通常为 `~/.pig/agent/`），基础模型 ID 与 `thinkingLevels` 分开存储；旧版组合 ID 缓存在本地归并，无需再次调用 CLI。`/model` 及补全只使用本地 JSON 和进程内列表，绝不启动 CLI。若首次后台加载尚未完成，可稍后重新打开模型选择器。以后的启动直接复用已保存目录，不联网刷新。需要更新（如账号或官方 CLI 变化）时，在正常可信联网会话中运行 `/agy models refresh` 显式替换目录；失败时保留上次成功的文件和列表。隐私、离线及非交互启动不会获取目录。

所有 `/agy` 命令均须由用户主动输入。`/agy on` 选择输入路由，`/agy off` 仅可在外部会话尚未建立归属时恢复普通 pig。一旦 ACP 会话创建，pig 会话仍为 Antigravity 专属，切换分支及重新打开均不会改变归属；使用 `/new` 开启普通 pig 会话。启动或恢复失败不会回退到 pig 模型。仅转发用户原始输入和服务端支持的图片附件。ACP 消息在 pig 中仅用于展示，不进入其他模型的上下文。

按正常中断键（默认 Esc）或 Web Stop 控件取消。已确认的取消保留部分回复。五秒内未收到取消确认则断开连接，保留绑定供后续明确恢复。不自动重试请求。

## 恢复和删除

`pig -r` 可以重新打开拥有持久化 ACP 绑定的 pig 会话。下一次明确操作需用户确认后恢复匹配的远端会话；拒绝时不会静默创建其他会话。`/agy close` 忘记远端绑定，但不清除专属归属；下一次确认输入会新建会话。临时工作区不是持久化项目存储。无持久化会话及隐私会话不能启动本集成。外部 Agent 专属会话不能原地转为隐私会话，应新建隐私会话。

通过 pig 的正常会话删除流程删除专属会话时，会调用现有关联清理处理器。仅校验确切所属会话及保存的远端 ID 后清理，失败则保留本地会话以便重试。即使本地 JSONL 进入废纸篓，外部删除也可能永久生效。测试不执行真实删除。

## 项目上下文

不会把 pig 项目内容复制进 Agent 的会话。Antigravity 在临时工作区内运行，按需通过宿主工具读取 pig 的真实项目文件，因此内容始终是最新的，且每次调用都经过 pig 的 `tool_call` 钩子。启动时的项目读授权允许读取 pig 项目根目录内的读工具；根目录之外的路径和其他工具仍需逐次确认。`/agy context` 不再追加任何内容，只会给出提示；也没有待清除的审核队列。

`/agy skills` 在本地列出可见 Skill 的名称及简介，不读取文件，也不发送给 Agent；Agent 可以通过受审核的 `read_skill` 宿主工具读取指定 Skill。

## 压缩

ACP 没有由客户端触发压缩的 RPC。Agent 可以公布 `compact` 斜杠命令；`/agy compact` 会在连接空闲时把它作为一次普通提示词发送，未公布该命令时会明确提示。自动压缩默认开启：每轮结束后，若 Agent 报告上下文窗口已用至少 80%，pig 会发送一次该压缩命令，直到用量回落到阈值以下才会再次触发。在用户全局设置里把 `agy.autoCompact` 设为 `false` 可关闭自动请求，`/agy compact` 仍然可用。

## 任务交接

在普通 pig 会话中，`/agy handoff` 让当前选择的 pig 模型根据有效对话生成简明任务总结。先审核、编辑草稿，再明确确认发送审核后的内容；取消不会向 ACP 发送消息。这不是系统提示词或历史记录的重放。

## 用量和诊断

`/agy usage` 按需查询官方 CLI 额度，也通过 `/usage` 和 Web 用量面板展示。ACP 上下文用量仅在服务端报告时显示，不估算未知额度或重置时间。

`/agy doctor` 初始化官方协议并报告能力。`/agy doctor session` 执行现有的显式空会话诊断，不发模型提示词或宿主工具。这些属于手动操作，不在 CI 中运行。

### 真实宿主工具探测

`php scripts/probe-tool.php --live` 是独立的手动诊断，不进 CI，也不被扩展在运行时调用。它复用用户现有的官方 CLI 登录，在交互式终端里启动真实桥和一个真实的 `agy acp` 会话，注册一个返回随机值的合成工具 `pig_echo_probe`，只发一条提示词要求模型调用它。随后验证 ACP HTTP MCP 握手、pig 的 `tool_call` 门禁、恰好一次执行以及模型回显的值与工具真实返回值完全一致；权限请求会显示并要求明确输入 `y`。`--inspect-permission` 只发同一条提示词但拒绝所有权限请求，仅打印脱敏元数据（会话是否匹配、标题、kind、字段名、可识别的合成值、服务器提供的 option kind），用于排查官方 CLI 的协议变化。若 pig 工作区在其他位置，可设置 `PIG_DIR`。

## 离线测试

相邻目录的 pig 工作区安装开发依赖后执行：

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests
```

若 pig 工作区在其他位置，可设置 `PIG_DIR`。原生夹具要求 loopback 宿主桥，验证临时工作区和会话身份，并测试模型和思考等级选择、宿主工具发现与执行、ACP 与宿主确认流程、展示记录、明确拒绝权限请求、取消、恢复，以及加载的项目规则不会被复制进 `session/new`。不使用真实账号、模型或 CLI。

测试集合包含纯协议模拟子进程、带鉴权的桥往返、原生状态事件及历史卡片回放。
