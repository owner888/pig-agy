# pig-agy（实验性）

使用纯 PHP 将 Google 官方 Antigravity CLI 接入 pig。ACP 传输 Agent 事件，本地 MCP 桥将选定工具交回所属 pig 会话执行，而不再实现一套工具执行器。不处理 Google Token，不调用 Google 内部 API。

[English](README.md)

## 当前阶段

当前提供交互式 ACP Agent 集成，**不是模型 Provider**。仅在操作者执行 `/agy chat`、配置命令，发送已审核的 `/agy handoff`，或明确开启 `/agy on`（或恢复 Antigravity 专属会话）后发送普通输入并确认会话连接时启动官方 agy。

- 复用 pig 的异步 JSON-RPC stdio 传输实现 ACP。
- 临时本地回环 HTTP MCP 服务需要认证，仅发布当前允许的工具，调用时再次校验可用性。
- 官方 Agent 保留原生会话、模型和思考等级选项。pig 仅通过现有可调用工具流程及权限 Hooks 执行宿主 MCP 请求，不在 pig 中重复执行观察到的 ACP 原生工具通知。
- 支持流式文本及思考、图片输入能力检查、明确取消、ACP 会话持久化绑定以及官方额度查询。暂不支持并行 MCP 调用。
- 仅返回模型可见的文本和图片，不发送 UI 细节或仅供程序访问的结构化结果。
- ACP 权限请求默认取消。对话框只显示服务端实际提供的选项；服务端提供时，“本会话始终允许”排第一项（回车即选中），其次允许一次，最后拒绝；按 Esc 取消失败视为拒绝。选择结果按服务端的选项 ID 原样回传，不会自行编造批准。这**不代表**所有 agy 原生工具已受限制。

## Google 服务边界

现行 [Antigravity 服务条款第 6 节](https://antigravity.google/terms)及 [FAQ](https://antigravity.google/docs/faq) 允许通过受支持的接口运行未经修改的 Agent，包括 ACP UI、Headless 委托及标准 MCP 工具；禁止将其变成外部 Agent Loop 的裸模型代理。pig-agy 保留 Antigravity 的实际 Agent 角色、原生会话历史及权限，而非替换其系统身份或当作推理后端。如需直接访问 Gemini API 或 Agent Platform，请使用 pig 已有的 Google Provider。另见 [Google 对 Provider 型集成的说明](https://github.com/google-antigravity/antigravity-cli/issues/1701)。

## 交互式 Agent 模式

加载扩展后，在受信任的交互式 pig 项目中运行：

```text
/model agy
/agy thinking
/agy mode
/agy usage
使用 pig 的 read 工具读取 README.md 并总结。
继续介绍其中的功能。
/agy cancel
/agy close
/new
```

在 pig 2.0.63 或更新版本中，`/model` 直接按 `agy/<官方模型ID>` 列出 CLI 自己的模型（来自 `agy models`，首次使用时获取一次），选中即在该模型上新建或恢复会话。该 ID 含思考等级（如 `gemini-4-neon-high`）；pig-agy 会拆成 ACP 会话的模型与思考等级两个选项，两者同时生效，底栏显示实际组合。`/model agy/<官方模型ID>` 可直接输入同一选择；仅在目录尚未取到时保留单行 `agy` 入口。Web 模型下拉也列出同一批条目。`agy` 是独立的外部 Agent 操作，与 `antigravity` 模型 Provider 区分，不注册或替换该 Provider。原有底栏模型行直接显示真实 ACP 模型、思考等级和执行模式，不额外占用路由状态行。`/agy on` 仅作为旧版 pig 的兼容入口。选择 agy 时，先激活输入路由，再执行可能挂起的 ACP 初始化及模型选择。初始化失败会保留选中状态，不启动普通 pig 模型。一旦 `session/new` 返回会话 ID，即使随后的执行模式或模型配置失败，该 pig 会话仍归 Antigravity 专属。`/agy off` 仅在尚未建立专属会话前可用；`/agy close` 关闭并忘记远程会话，但保留专属归属（下次输入新建 ACP 会话）。需要普通 pig 会话时使用 `/new`。普通 pig 会话不受影响。内置及扩展斜杠命令保持正常处理；agy 被选中时（包括尚未建立会话），到达输入 Hook 的其他斜杠/文件提示及后台输入会被阻止。不将普通 pig 排队消息发给 ACP，ACP 请求失败也不会回退到 pig 模型。`/agy chat <prompt>` 仍可单次发送，不带提示词则打开编辑器。仅在服务端声明支持图片输入时原样转发用户附件，展示记录保存图片数量，不重复保存 base64。每次请求只将用户原始消息发送给同一个官方 ACP 会话，不重放 pig 系统提示词或历史，不调用 pig 模型。使用支持 `toolExecutionRenderer(persist: true)` 持久化记录的 pig 2.0.62 或更新版本时，真实宿主工具事件复用 TUI 与 Web 的原生卡片，保存的提示词、工具及回复记录在回放时不会重复绘制。Web 与终端最终回复都使用原生 assistant 消息组件，因此与其他模型一致：不再有 Antigravity 标题、`You`、`Antigravity reply` 等标签。处理中的文本及思考直接流式显示在会话里，随会话一起滚动。展示记录的模型内容为空，不进入其他 pig 模型上下文。不支持持久化记录的旧版 pig 继续使用旧 TUI Markdown/工具卡片记录与 RPC/Web 文本状态回退。官方 CLI 保留自己的 ACP 历史。原生 ACP 工具事件只用于展示，pig MCP 工具卡片来自实际宿主执行，不重放事件执行工具。实际 pig 宿主调用通过 pig 现有会话编解码保留真实参数、内容块（包括图片）、中间结果及 Renderer 细节。在 pig 2.0.59 或更新版本（支持 `createToolExecutionComponent`）中，TUI 实时和历史卡片均使用与普通 pig 相同的原生工具定义及注册 Renderer 链，包括 codemode 与扩展专用渲染器。Web 复用自己的原生卡片组件，而非 PHP 渲染回调。旧版 pig-agy 写入 JSONL 的展示记录仅保存预览，因此继续使用现有通用卡片；同一个旧会话中的新调用会保留完整结果。普通 pig 自身的历史工具消息不受影响。观察到的原生 agy 操作仍使用通用状态卡片，不重复保存其原始参数或结果。关闭、切换或重新加载 pig 会话时，会关闭子进程及工具桥，不清除已保存的绑定。专属会话还通过现有 Hooks 阻止普通 pig 模型轮次、pig 模型压缩及分支摘要请求；其他扩展独立发起的单次模型请求不属于输入路由。

TUI 中运行 ACP 提示时，按 pig 正常的中断键（默认 Esc）即可取消，也可以在交互界面执行 `/agy cancel`。立即停止宿主工具，并向官方 ACP 发送 `session/cancel` 通知。服务端确认取消后，保留部分回复、工具状态及已有会话；五秒内未确认则关闭连接，已保存的绑定仍可用于之后明确恢复。权限对话框仍能收到 Esc 并关闭，不自动重试请求。已断开的保存会话可在下一次用户明确操作时经过正常授权后恢复。

### 恢复 ACP 会话

pig 保存会话时，pig-agy 在本地自定义条目中仅记录官方 ACP 会话的不透明 ID 及生成的临时工作区名称，不进入模型上下文。即使从未调用 pig 模型，ACP-only 会话也通过 pig 已有会话机制持久化。重新打开同一 pig 会话时自动恢复 Antigravity 输入路由。发送提示词或选择配置时，经明确确认当前项目工具授权后，通过 `session/resume` 恢复官方会话。不向任何模型重放历史，保留服务端当前模型、思考等级和执行模式。重新建立 MCP 桥，本地权限授权不会自动恢复。

绑定属于 pig 会话 ID，而非分支：`/tree` 不会回退独立的 ACP 历史，fork 或新建 pig 会话不会继承远程会话。`/agy close` 忘记远程绑定但保留专属归属，下次输入新建官方会话。服务端拒绝恢复时明确报错，不会偷偷新建会话。临时原生工作区存在时复用，被系统清理后将重建为空目录，它不是持久项目存储。`--no-session` 不保存绑定。真实 CLI 1.5.22 已验证关闭空会话并重启子进程后的恢复，无需模型提示词。

### 联动删除会话

使用 pig 2.0.58 或更新版本（支持 `registerSessionDeletionHandler`）时，在正常 `pig -r` 或 `/resume` 列表删除 Antigravity 专属会话，会先清理其官方 CLI 对话，再删除本地 JSONL。pig 原有的删除授权已经足够，不再弹出 agy 二次确认。所有已保存的 ACP ID（包括此前经 `/agy close` 关闭的对话）均校验确切所属 pig 会话后，通过官方 CLI 逐个删除。已经不存在的 ID 视为清理完成；其他失败会保留本地会话以便重试。外部历史是永久删除，即使本地 JSONL 进入系统废纸篓。初始选择器的清理需要用户级安装并启用 pig-agy；旧版 pig 尚无该 Hook。多用户 SQL Web 会话不会使用守护进程凭据删除外部对话。已用新建的官方 CLI 空测试会话验证联动删除：测试 JSONL 与确切远程 ID 均已删除，未发送模型提示词。

默认发布已激活的直接调用工具 `read`、`find` 和 `grep`；可按下文显式启用 `codemode`。read 激活且 pig 有可发现的 Skills 时，也会发布紧凑的 `read_skill` 目录。首次启动对话框明确授权本次 ACP 会话读取本地项目中当前启用的内置只读工具；先解析实际路径再检查范围，项目外路径、指向项目外的符号链接、后续激活的工具、自定义替代工具及远程工具操作不属于该授权。已经在 ACP 中明确批准的相同 MCP 工具及参数不再重复弹出宿主确认，单次授权使用后失效。对已识别的宿主工具选择“本会话始终允许”后，该工具在本次 ACP 会话内不再询问，agy 与 pig 两侧都不会重复弹窗，关闭会话后失效。每次宿主调用始终经过 pig 现有工具执行流程及权限 Hooks。ACP 自身权限请求仍需在服务端提供的选项里选择；服务端提供始终允许时菜单默认停在该项，按 Esc 则拒绝。不直接导出写入、Shell 或 `model-only` 工具。

agy 通过 `--sandbox` 在临时工作区运行，仍使用自身原生权限（包括既有授权）。agy 原生操作**不经过 pig 权限 Hook**，临时工作区不保证原生操作不能访问其他已获授权的路径。首次会话确认会明确说明这一区别。拒绝无交互界面、不受信任或隐私模式的 pig 会话。操作者未切换模型时使用 CLI 当前的模型选择。

Antigravity 会话中的 `/model` 仍列出同一批 `agy/<ID>`，选中即切换到对应模型与思考等级；`/agy model` 及 `/agy thinking` 使用官方 ACP 会话的 `configOptions` 打开同一选择，也可以指定服务端声明的准确 ID，例如 `/agy model <id>` 或 `/agy thinking <level>`。选择只修改所请求的 ACP 会话配置，不发送模型提示词；切换模型后使用服务端返回的新思考等级选项，不可用值会在本地拒绝。保留现有 ACP 会话历史。如果会话尚未创建，首次选择将打开与 chat 相同的已获授权会话。

新 ACP Agent 会话默认请求官方 `auto` 执行模式，保留 `--sandbox`。`/agy mode` 可选择服务端实际提供的模式，也可直接指定已声明的 ID，例如 `/agy mode default`、`/agy mode plan` 或 `/agy mode auto`。选择在当前会话内生效，并显示在回复标题中。如果服务端未提供 auto，扩展会提示保留服务端模式。Auto 是 agy 自身的常规操作权限策略，不是无条件批准；必需的 ACP 确认与 pig 工具、脚本审核规则保持不变。已通过真实 CLI 1.5.22 的空会话配置请求验证。随后实际以 `auto` 调用 codemode 时，即使配置了官方 MCP 允许规则，`agy_tool_safety` 仍对自定义工具发出 ACP 确认；auto 不会消除此确认。

对于普通 ACP MCP 权限提示，可通过 Antigravity 官方 `/permissions` 工具规则配置，例如 `mcp(pig-tools/read)`、`mcp(pig-tools/find)`、`mcp(pig-tools/grep)`。扩展不会修改 CLI 的权限设置，也不会覆盖必须确认的请求。ACP 会话关闭后，项目只读授权失效。

### 关闭 agy 自身的权限提示（`agy.skipPermissions`）

在用户级 `~/.pig/agent/settings.json` 中配置 `{"agy": {"skipPermissions": true}}` 后，pig-agy 会向 `agy acp` 传入官方参数 `--dangerously-skip-permissions`，agy 不再询问其原生操作。该设置只读取全局文件，项目内的 `.pig/settings.json` 无法为克隆项目打开它；`--sandbox` 保留。它只关掉 agy 原生提示：pig 的宿主 MCP 工具调用仍经过 pig Hooks，真正收到的 ACP 权限请求仍需要选择。默认关闭；修改后重启 pig（`/reload` 也会重新读取扩展）。

### 关闭 pig 的逐次宿主确认（`agy.skipHostReview`）

在同一全局文件中配置 `{"agy": {"skipHostReview": true}}` 后，本次会话内不再为每次 pig 宿主工具调用弹出 “Antigravity requests pig tool” 对话框，不再区分工具与参数。它与 `agy.skipPermissions` 同属你本人的设置，只读全局文件，默认关闭。其余限制全部保留：pig 的 `tool_call`/`tool_result` Hooks、codemode 沙箱与嵌套校验，以及真正到达的 ACP 权限请求。仅在你不介意 agy 不询问就运行这些宿主工具时使用；该设置只影响 `read`、`find`、`grep`、`codemode`。

### 连会话启动确认也不等（`agy.skipStartupApproval`）

配置 `{"agy": {"skipStartupApproval": true}}` 后，该对话框直接放行，且不往对话里插入任何说明：底栏已经标明当前是 agy。同样只读全局文件，默认关闭；不配置时仍每次会话弹一次。

## 轻量项目上下文与 Skills

新建或恢复 ACP 会话时，经原有会话启动确认后，仅通过服务端声明支持的官方追加接口提供当前受信任本地项目中适用的规则文件。不追加 pig 完整系统提示词、全局个人指令、历史、工具 Schema 或另一套 Agent 工作流。同一 Git 项目中的适用规则最多加载 12 KB；较大的文件以项目相对路径引用，不从中间截断规则。如果不支持追加，扩展明确提示，仅保留通过 pig read 读取规则的方式，不偷偷注入到普通提示词。

`read_skill` MCP 工具提供 pig 当前可发现 Skills 的精简名称及说明（尊重 `disable-model-invocation`）。仅在 pig 的直接 read 工具激活时可用。按名称读取 Skill 需要按需批准，再经 pig 真实 read 工具及权限 Hooks 执行；只有批准后才返回内容及资源目录位置。初始上下文不复制 Skill 正文或绝对路径。项目上下文和 Skills 目录不需要额外模型请求。

## 可选 codemode

pig 默认注册的 codemode 未激活且为 `model-only`。需要通过 ACP 调用时，可在 pig 现有项目配置 `.pig/settings.json` 中显式启用：

```json
{
  "defaultTools": ["+codemode"],
  "toolExposure": {"codemode": "direct"}
}
```

请将这些键合并到已有配置中，保留其他工具设置，仅在受信任项目中使用。修改后重启 pig，例如：

```text
/agy chat 使用 pig 的 codemode，通过 read 工具读取 README.md 并总结。
```

工具桥要求精确的 `toolExposure.codemode` 条目，且 codemode 处于已激活的 `direct` 状态。通配符 exposure 或单纯激活均不足以导出。扩展不自行修改设置。此配置也使该 pig 会话中的其他扩展能够调用 codemode；删除覆盖项即可恢复 `model-only`。

每段脚本均需明确审核代码，通过精确匹配的 ACP 批准或宿主对话框授权。对 codemode 选择“本会话始终允许”是一次明确决定，覆盖该会话后续脚本；沙箱及 pig Hooks 每次仍会执行。codemode 不属于项目只读授权，可访问 pig 正常提供给脚本的工具，包括可能产生副作用的工具。保持现有 codemode 沙箱、嵌套工具校验及 pig 权限 Hooks，仅批准可接受的脚本内容。不另建 PHP 执行器，不修改 pig 核心。MCP 描述保留现有精简 codemode 说明及发现函数，加上当前可用读取及搜索工具的 PHP 签名，不重复完整嵌套工具目录；推荐相关操作合并为一段脚本、单次普通读取优先直接 read，减少仅为发现工具签名而执行的脚本，不改变权限。默认不导出、精确启用、脚本拒绝、嵌套读取成功及嵌套 Hook 拒绝均已离线验证。

## 用量与额度

`/agy usage` 按需调用官方 `agy usage --json` 子命令，同一额度来源以 **Antigravity CLI** 名称出现在 pig 的 `/usage` 与 Web Usage 面板。每周和五小时剩余额度及重置时间均直接取自 CLI 的实际额度分组，未知重置时间保持未知。不调用内部额度 API，不进行后台轮询。

ACP 返回 `usage_update` 时，pig-agy 在支持外部 Agent 的原有底栏上下文/模型行显示最近一次报告的上下文使用量（`used / size`，旧版使用状态栏回退），并在完成的 TUI 记录中保留该值；只有 ACP 明确报告金额和币种时才显示累计成本。这不是 pig 自身的 Token 账本或单轮计费，不混入其统计；没有报告值时不进行估算。`/agy usage` 也会显示已有的 ACP 上下文报告。关闭 ACP 连接或切换 pig 会话会清除独立指示器。

## 安装

按照[官方说明](https://antigravity.google/download/)安装 Antigravity CLI，并在官方界面登录。使用当前版本的 pig 安装扩展：

```sh
pig install git:github.com/owner888/pig-agy
```

安装后普通启动（包括 `pig -r` 和 `pig -c`）自动加载扩展，无需临时传入 `--extension`。如需固定当前实验版本，可使用 `git:github.com/owner888/pig-agy@v0.1.11`。未固定版本时可通过 `pig update git:github.com/owner888/pig-agy` 更新。

使用 `pig -r` 恢复 Antigravity 专属会话后直接正常输入即可，自动恢复输入模式，并在首条提示时重新连接其官方 ACP 会话。之前仅使用普通 pig 模型、没有 ACP 绑定的长对话不会自动重放给 Antigravity，请使用下面的人工审核任务交接功能。

## 普通 pig 对话的任务交接

使用 `pig -r` 打开原对话，然后执行：

```text
/agy handoff
```

使用当前选择的 pig 模型，通过 pig 已有的预算感知分支总结机制生成简明任务交接摘要。这是使用当前 pig Provider 的模型请求（可能产生正常用量），不会压缩或修改原会话。排除大量工具结果及 ACP 仅展示记录，要求总结目标、约束、决策、文件及后续工作，不包含凭证、原始历史或系统指令。

在编辑器审核并修改草稿，再明确选择 **Send reviewed handoff**。仅将这份已批准的文字作为普通用户消息发送给官方 ACP Agent，并开启 Antigravity 输入模式。生成或审核时按 Esc，或选择 Cancel，不向 ACP 发送任何内容。这是任务交接，不是无损上下文或缓存转移；有缺失信息可在审核时补充。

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

该命令在临时工作区提交一次官方 ACP 提示词，仅暴露合成 echo 工具。工具返回模型事先不知道的本地随机值；成功需要 pig 权限 Hook 调用一次、工具执行一次，且最终回复与随机值完全匹配。如果 ACP 请求权限，操作者必须输入 `y` 明确批准本次调用。拒绝其他操作、非交互式运行和额外权限请求。即使服务端也提供始终允许，诊断仍只选择单次批准。不自动重试，不在 CI 中运行。

真实 CLI 1.5.22 验证已到达 MCP echo 工具的 ACP 确认阶段。前几次请求在宿主工具执行前被取消。通过权限协议检查确认真实显示标题为 `Run mcp_pig-tools_pig_echo_probe`、`kind: other`，且 `rawInput.text` 为预期参数；手动确认机制现已精确匹配该动作。`--inspect-permission` 提交一次真实提示词、取消所有权限并阻止宿主工具执行，只报告协议字段。随后在 1.5.22 上，操作者明确批准一次 ACP 权限请求，真实链路验证成功：权限请求一次、pig 权限 Hook 调用一次、工具执行一次、模型准确返回随机验证字符串，最终状态为 `end_turn`。

## 离线测试

相邻目录有包含开发依赖的 pig 源码时执行：

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/BridgeTest.php tests/AgentModeTest.php tests/TranscriptTest.php tests/InputRouterTest.php tests/ResumeTest.php tests/UsageTest.php tests/CancellationTest.php tests/HandoffTest.php tests/DeletionTest.php tests/ProjectContextTest.php
```

可用 `PIG_DIR` 指定其他 pig 源码目录。测试启动真实 PHP 模拟 ACP 子进程，连接本地 MCP 桥，发现并执行模拟 echo 工具，返回文本和思考事件。另测试真实 `tool_call` 权限 Hook、禁用工具、非法参数、无认证请求、取消及进程退出。Agent 模式测试使用临时项目中的真实 pig 读取及搜索工具，验证同一 ACP 会话的多轮提示、动态模型、思考等级及执行模式选择和更新、范围授权、单次授权凭证、项目外及符号链接的拒绝、宿主 Hooks 和动态禁用工具；未安装 fd/rg 时验证原工具的正常缺失依赖错误。会话展示测试验证原生事件与宿主卡片去重、不完整状态处理、实际 TUI 渲染以及不进入 pig 模型上下文。输入路由测试验证显式开启、专属会话自动恢复、原始文本与图片转发、专属会话中阻止 pig 提示及模型压缩，以及拒绝后不回退到其他模型。恢复测试重新打开真实 pig 会话文件，在两次模拟 ACP 子进程间恢复会话，保留执行模式、刷新工具桥并拒绝跨会话绑定或恢复失败后的隐式新建。用量测试覆盖官方额度格式、未知重置时间、实际 ACP 上下文更新及缺失费用；真实 CLI 额度获取也已独立验证。不需要账号或模型请求。

## 验证与限制

已登录 CLI 上的 ACP/MCP 合成工具完整链路已验证通过。开发者也在真实终端验证了交互式读取、codemode 嵌套读取及普通输入路由。原生工具权限边界及其他宿主工具仍需单独验证。持久化 Web 原生卡片与消息接线已通过模拟 ACP 和浏览器 Fixture 测试，真实浏览器会话仍需手动验证。本扩展不注册底层模型 Provider，也不绕过 pig 权限或 Google 服务限制。

参考：[Antigravity ACP](https://antigravity.google/docs/cli/acp/)、[ACP 会话协议](https://agentclientprotocol.com/protocol/session-setup)、[Antigravity MCP](https://antigravity.google/docs/mcp/)。
