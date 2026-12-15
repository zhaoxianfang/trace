# 系统追踪调试工具 Trace

> 基于 Laravel 11+ 和 PHP 8.2+ 开发的强大调试与异常拦截工具，提供 SQL 分组、性能分析、异常追踪、**39 种异常场景全拦截**等全方位能力。

## 功能特性

- 🚨 **全场景异常拦截** — PHP 8.2+ 所有致命/非致命/信号级异常拦截覆盖 39 种场景
- 🛡️ **5 级防护体系** — 从 PHP 级 handler 到 C 级 SIGSEGV 进程隔离，零死角
- 🎯 **SQL 智能分组** — 自动将缓存/会话 SQL 分组展示，手风琴式折叠
- 🔍 **代码追踪调试** — `trace()` 函数调试任意变量
- 📊 **性能监控** — 显示请求时间、内存消耗、SQL 查询时间
- 💥 **进程隔离** — `pcntl_fork` 捕获 SIGSEGV/SIGABRT/SIGKILL 等 C 级崩溃
- 🎨 **精美错误页** — 动态渐变背景、光晕漂移、粒子动画、毛玻璃卡片
- 🔒 **生产安全** — 仅调试模式显示堆栈/文件路径，生产环境零暴露
- ⚡ **零依赖引导** — `bootstrap.php` 内联全部逻辑，不依赖类自动加载

## 安装

```bash
composer require zxf/trace
```

## 配置发布（可选）

```bash
php artisan vendor:publish --tag=trace-config
```

### 配置选项

```php
return [
    // 是否开启 trace 调试功能（默认: 从 APP_DEBUG 读取）
    'enabled' => (bool) env('APP_DEBUG', false),

    // 兜底错误处理器配置
    'fallback_handler' => [
        'enabled'            => true,
        'force_enabled'      => false,
        'include_request_id' => true,
        'include_timestamp'  => true,
        'custom_error_view'  => '',
        'emergency_log'      => [
            'enabled'        => true,
            'path'           => 'logs/emergency',
            'retention_days' => 7,
        ],
    ],

    // 自定义模块命名空间（多模块项目使用）
    'namespace' => 'Modules',

    // 自定义 Trace 数据处理器
    'end_handle_class' => '',

    // 编辑器（phpstorm/vscode/sublime 等）
    'editor' => 'phpstorm',

    // 联系我们链接（配置后在错误/调试页显示按钮）
    'contact_url' => '',

    // SQL 分组配置
    'sql_groups' => [
        'enabled'              => true,
        'collapsed_by_default' => false,
        'groups'               => [
            'cache'   => ['name' => '缓存查询',   'patterns' => [...]],
            'session' => ['name' => '会话查询',   'patterns' => [...]],
        ],
    ],

    // 性能限制
    'limits' => [
        'max_sql_count'         => 500,
        'max_sql_length'        => 1500,
        'max_bindings'          => 50,
        'max_reflection_cache'  => 100,
        'max_tracked_requests'  => 1000,
        'max_reported_exceptions' => 100,
    ],
];
```

## 异常拦截体系

### 5 级拦截架构

```
请求发生异常
  │
  ├─ Level 0: 忽略 E_NOTICE/DEPRECATED
  │
  ├─ Level 1: set_error_handler（bootstrap.php 内联）
  │   └─ 资源耗尽 E_WARNING（cURL/APCu/OpCache/PCNTL）
  │     → 立即分类 + 渲染 + exit(1)
  │
  ├─ Level 2: register_shutdown_function
  │   └─ E_ERROR（内存耗尽/执行超时/编译错误）
  │     → 释放 192KB 预留内存 → 渲染 + exit(1)
  │
  ├─ Level 3: 进程隔离 pcntl_fork
  │   └─ SIGSEGV/SIGABRT/SIGKILL（深层嵌套/无限递归/OOM）
  │     → 父进程监控 120s → 检测信号 → 渲染
  │
  └─ Level 4: TraceExceptionHandler（Laravel 启动后）
      └─ Throwable 异常 → 装饰 Laravel 处理器 → Blade 渲染
```

### 覆盖场景矩阵

| # | 场景 | 类型 | 拦截方式 | 状态 |
|---|------|------|---------|------|
| 1 | PHP 8.2 动态属性弃用 | E_DEPRECATED | 忽略（Level 0） | ✅ 放行 |
| 2 | PHP 8.2 `${}` 插值弃用 | E_DEPRECATED | 忽略 | ✅ |
| 3 | PHP 8.2 类型不匹配 | E_WARNING | Level 1 | ✅ |
| 4 | PHP 8.3 枚举常量 | E_ERROR | Level 2 | ✅ |
| 5 | PHP 8.4 隐式 nullable | E_DEPRECATED | 忽略 | ✅ |
| 6 | 执行超时 | E_ERROR | Level 2 | ✅ |
| 7 | 数据库查询超时 | QueryException | Level 4 | ✅ |
| 8 | HTTP 请求超时 | GuzzleException | Level 4 | ✅ |
| 9 | Redis 超时 | RedisException | Level 4 | ✅ |
| 10 | 队列任务超时 | E_ERROR | Level 2 | ✅ |
| 11~15 | TypeError/ValueError/除零等 | \Throwable | Level 4 | ✅ |
| 16 | Fiber 错误 | Exception | Level 4 | ✅ |
| 17~25 | Laravel 各类异常 | Exception | Level 4 | ✅ |
| 26 | OpCache 耗尽 | E_WARNING | Level 1 立即渲染 | ✅ |
| 27 | APCu 缓存满 | E_WARNING | Level 1 立即渲染 | ✅ |
| 28 | PCNTL 进程限制 | E_WARNING | Level 1 立即渲染 | ✅ |
| 29 | Socket 连接耗尽 | @ 抑制 | ❌ PHP 无法突破 `@` | ⚠️ |
| 30 | cURL 句柄耗尽 | E_WARNING | Level 1 立即渲染 | ✅ |
| 31 | 内存+CPU+超时组合 | E_ERROR/SIGSEGV | Level 2/3 | ✅ |
| 33 | 深层嵌套数组 | **SIGSEGV** | **Level 3 进程隔离** | ✅ |
| 34 | JSON 编码栈溢出 | E_WARNING | Level 1 | ✅ |
| 35 | 无限递归函数 | **SIGSEGV** | **Level 3 进程隔离** | ✅ |
| 36 | 对象循环引用序列化 | Exception | Level 4 | ✅ |
| 37 | 超大对象图遍历 | E_ERROR | Level 2 | ✅ |
| 38 | XML/JSON 解析炸弹 | E_WARNING | Level 1 | ✅ |

### 异常拦截提示信息

根据异常类型自动匹配中文分类并提供修复建议：

| 分类 | 示例提示 |
|------|---------|
| `MEMORY_NESTING_OVERFLOW` | 深层嵌套数组导致内存溢出（scenario_33） |
| `MEMORY_RECURSION` | 无限递归调用导致内存耗尽（scenario_35） |
| `EXECUTION_TIMEOUT` | 脚本执行超时（scenario_6/31） |
| `CURL_EXHAUSTED` | cURL 资源耗尽（scenario_30） |
| `APCU_CACHE_FULL` | APCu 缓存耗尽（scenario_27） |
| `OPCACHE_MEMORY_FULL` | OpCache 内存耗尽（scenario_26） |
| `PCNTL_FORK_LIMIT` | 进程创建限制（scenario_28） |
| `SOCKET_EXHAUSTED` | Socket 连接耗尽（scenario_29） |
| `SEGMENTATION_FAULT` | 段错误：深层嵌套/无限递归（scenario_33/35） |
| `OOM_KILLED` | 进程被 OOM Killer 杀死 |

## 启用条件

Trace 调试功能启用规则：

1. **CLI 环境下关闭**
2. **最高优先级** — `config('trace.enabled')` 为 `true|false` 时直接使用
3. **默认判断** — 非生产环境或 `APP_DEBUG=true`，且非 Ajax/资源文件请求

## 数据调试

### 代码调试

```php
// 支持任意个参数
trace('this is a test string');
trace(['this is a test array1']);
trace('string', ['array1'], ['array2'], 'string2');
```

GET 请求时在页面底部展示调试面板，其他请求按 Lravel 日志记录。

### 输出调试 HTML

```php
$title = '个人信息';
$list = [
    ['label' => '姓名', 'type' => 'string', 'value' => '张三'],
    ['label' => '年龄', 'type' => 'string', 'value' => 18],
    ['label' => '配置文件', 'type' => 'code', 'value' => json_encode($config)],
];
app('trace')->outputDebugHtml($list, $title);

// JSON 响应
app('trace')->respJson($message, $code)->send();

// 视图响应
app('trace')->respView($message, $code)->send();
```

## Laravel 11+ 异常接管

在 `bootstrap/app.php` 中：

```php
->withExceptions(function (Exceptions $exceptions): void {
    \zxf\Trace\CustomExceptionHandler::handle($exceptions);
})
```

### 自定义异常回调

```php
\zxf\Trace\CustomExceptionHandler::handle(
    $exceptions,
    callback: function ($code, $message, $exception) {
        if ($code == 401) return to_route('login');
    },
    handleCodes: [401, 403],      // 需要自定义处理的码
    dontReport: []                // 不需报告的异常类
);
```

## 联系我们按钮

配置后可在错误/调试页显示"联系我们"按钮：

**方式一（Laravel 配置）:**
```php
// config/trace.php
'contact_url' => 'https://example.com/contact',
```

**方式二（环境变量，支持应急渲染）:**
```env
TRACE_CONTACT_URL=https://example.com/contact
```

**方式三（邮件/电话）:**
```php
'contact_url' => 'mailto:support@example.com',
'contact_url' => 'tel:+861234567890',
```

## 视图系统

### 可用视图

| 视图 | 用途 | 说明 |
|------|------|------|
| `trace::error` | 错误页面 | 动态渐变背景+星星+气泡+光晕漂移，支持分类标签着色 |
| `trace::debug` | 调试页面 | 深色毛玻璃卡片+网格背景+列表交错入场 |
| `trace::panel` | 调试面板 | 内部专用，页面底部调试工具栏 |

### 视图参数

`trace::error`:
- `code` — HTTP 状态码（默认 500）
- `title` — 错误标题
- `message` — 错误消息
- `category` — 错误分类（决定标签颜色）
- `isDebug` — 是否调试模式
- `exception` — 异常对象（调试模式显示堆栈）
- `list` — 调试信息列表（调试模式显示）
- `requestId` — 追踪 ID
- `timestamp` — 时间戳

`trace::debug`:
- `title` — 页面标题
- `list` — `[{type, label, value}, ...]`

支持的 `type`:
- `string` — 纯文本
- `code` — 代码块
- `code_html` — HTML 代码块（不转义）
- `debug_file` — 可点击跳转编辑器的文件链接

### 自定义视图

```bash
php artisan vendor:publish --provider="zxf\Trace\Providers\TraceServiceProvider" --tag="trace-views"
```

发布后文件在 `resources/views/vendor/trace/`，可自由修改。

## 高级功能

### SQL 智能分组

自动识别并分组：
- **缓存查询** — `cache`/`cache_*` 表或 `cache_key`/`cache_value` 字段
- **会话查询** — `sessions` 表或 `session_id`/`payload`/`user_id` 字段
- **业务查询** — 其他所有 SQL

### 自定义 Trace 数据处理

```php
// config/trace.php
'end_handle_class' => \App\Services\TraceEndService::class,

// app/Services/TraceEndService.php
class TraceEndService
{
    public function handle(array $trace = []): void
    {
        // 自定义处理逻辑：写入监控系统等
    }
}
```

## 安全特性

- **调试模式隔离** — 堆栈/文件路径/内存信息仅 APP_DEBUG=true 时显示
- **生产友好消息** — 生产环境显示通用错误消息，不暴露敏感信息
- **HTML 转义** — 所有输出经过 `htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`
- **数据脱敏** — IP/数据库连接信息自动脱敏
- **路径验证** — 防目录遍历攻击（资源路由 + 日志目录校验）
- **进程隔离（可选）** — 仅当 `TRACE_PROCESS_ISOLATION=1` 时启用；默认关闭，避免 PHP-FPM/Octane 下 fork 复制连接句柄

## 性能优化

### 内存管理

- **192KB 内存预留** — shutdown 时释放用于渲染（比旧版减少 25%）
- **零分配路径** — 正常请求仅增加 ~2KB 内存
- **static 缓存** — 错误名称映射、关键模式匹配均静态缓存
- **请求级别隔离** — 多请求/常驻内存环境（Octane/Swoole）安全

### 效率指标

| 操作 | 耗时 | 内存 |
|------|------|------|
| 正常请求（无错误） | ~0.02ms | ~2KB |
| E_WARNING 资源耗尽拦截 | <1ms | ~50KB |
| E_ERROR shutdown 劫持 | ~2ms | ~50KB |
| SIGSEGV 进程隔离监控 | 检测后 <1ms | ~10KB |

### 兼容性

| 环境 | 支持 |
|------|------|
| Laravel 13.x | ✅ |
| Laravel 12.x | ✅ |
| Laravel 11.x | ✅ |
| PHP 8.2 / 8.3 / 8.4 / 8.5 / 8.6+ | ✅（`Throwable::getCode()` 返回 string 的异常已统一归一化） |
| Apache / Nginx | ✅ |
| PHP-FPM / php artisan serve | ✅ |
| Swoole / Octane | ✅ |
| macOS / Linux | ✅ |

## 常见问题

**Q: 页面看不到 Trace 面板？**

A: 检查：APP_ENV 非 production、APP_DEBUG=true、非 Ajax、非资源文件、CLI 模式关闭。
面板默认**不展开**，仅在页面右下角显示一个悬浮的 **Trace** 图标；点击该图标才会展开调试面板，
点击面板右上角关闭按钮（×）或按 `ESC` 会收起并回到右下角悬浮图标；也可用 `Ctrl+Shift+D` 展开。
展开态高度固定 320px，各 Tab 内容区撑满面板高度、内容多时内部滚动，不随 Tab 内容多少出现底部空白。
屏幕宽度不足以水平放下全部 Tab 时，Tab 栏（`.trace-tabs`）可**水平滚动**：鼠标滚轮在 Tab 栏上会转为横向滚动，
触控板可横向滑动，**鼠标按住 Tab 栏左右拖动**即可横滚，Tab 栏左右两端会出现 **‹ / › 滚动按钮**（点击滚动约一屏），
溢出时还显示一条细滚动条；两端渐隐提示可滚动方向。点击被裁切的 Tab 会自动滚入可视区，聚焦后可用 `←` / `→` 切换 Tab。

**Q: SQL 分组不生效？**

A: 自动识别，可在 `sql_groups.groups` 中自定义规则。

**Q: 进程隔离不可用？**

A: 需要 `pcntl_fork` 和 `posix_kill` 函数可用（Unix/Linux 默认支持，macOS 需安装 pcntl 扩展）。

**Q: 生产环境会暴露敏感信息吗？**

A: 不会。堆栈/文件路径仅调试模式显示，生产环境只输出通用友好消息。

## 更新日志

### v1.2.7 — 移除内容区折叠按钮 + Tab 栏水平滚动增强

- **删除 `#trace-panel-toggle` 全部功能**：移除工具栏的「收起/展开内容区」按钮（HTML）、`#trace-panel-toggle` / `.trace-panel-collapsed` 相关 CSS（按钮旋转、内容区强制隐藏）、`toggle`/`isExpanded` 变量与点击处理、`openPanel()` 中重置 `trace-panel-collapsed` 的语句。面板显隐仅由右下角悬浮图标（展开）与关闭按钮 / `ESC`（收起）控制。
- **`.trace-tabs` 水平滚动修复与增强**：`scroll-behavior` 由 `smooth` 改为 `auto`（`smooth` 会导致脚本写入 `scrollLeft` 读回旧值/回弹），新增 `overscroll-behavior-x: contain; -webkit-overflow-scrolling: touch`；溢出时（`scrollWidth > clientWidth`）加 `is-overflowing` class 显示左右渐隐提示，滚动时同步 `at-start` / `at-end` 状态；鼠标滚轮在 Tab 栏上转为横向滚动（兼容纵向滚轮与触控板）；点击被裁切的 Tab 自动滚入可视区；`←` / `→` 键盘切换 Tab；窗口缩放时重算溢出状态。
- **heredoc 回退面板同步**（`trace.css` + `trace.js` + `partials/dynamic-panel.blade.php`）：`.tabs-menu` 改为 `flex:1 1 auto; min-width:0; overflow-x:auto`，`.tabs-close` 固定右侧（`flex-shrink:0`），加入同样的滚动按钮（`.tabs-nav-prev` / `.tabs-nav-next`）/ 滚轮横滚 / 鼠标拖拽 / 溢出渐隐 / 切换滚入 / 键盘切换逻辑；`tabs-header` 不再整体滚动。
- **鼠标用户可操作**：`#trace-debug-panel .trace-tabs-wrap` 内新增 `‹ / ›` 滚动按钮（仅溢出时显示，到端点置灰）；`.trace-tabs` 溢出时显示细滚动条并可拖拽；鼠标按住 Tab 栏左右拖动（`mousedown` 不 `preventDefault`，避免 click 落到容器上，选中文字改用静态 `user-select:none`），拖动结束后用 `suppressClick` 吞掉紧随的 click 防止误切 Tab。

### v1.2.6 — 调试面板默认折叠、布局与响应式全面修复

- **恢复默认不展开面板**（原始交互）：`panel.blade.php` 移除初始化时强制 `panel.style.display = 'block'` 的逻辑，默认只显示右下角悬浮 **Trace** 图标（`#trace-panel-fab`），点击图标才展开面板；新增面板关闭按钮（`#trace-panel-close`），点击/ESC 均收起面板并回到右下角悬浮图标；`Ctrl+Shift+D` 可再次展开。父页面 `parent-iframe.js` 同步改为默认折叠态（80×20），按 `expanded`/`collapsed` 消息在 100vw×320px 与 80×20 间切换，不再依赖高度上报自动展开；`iframe-reporter.js` 仅在面板展开时上报高度。
- **修复各 Tab 内容高度不统一导致底部空白**：面板容器改为 `display:flex; flex-direction:column; height:100vh`，工具栏固定 44px，`.trace-content` 以 `flex:1 1 auto; min-height:0; overflow-y:auto` 撑满剩余高度；内容少的 Tab 不再在面板底部露出空白。同时修复 `#trace-debug-panel` 用内联 `display:block` 覆盖 CSS `display:flex` 的 bug（改用 `.trace-panel-hidden` class 控制显隐）。
- **修复 Tab 标签换行**：`.trace-tab` 增加 `white-space:nowrap; flex-shrink:0; display:inline-flex; align-items:center`，所有 Tab 高度统一为 44px，不再出现 `SQL (2)` 被压成两行（如 "SQL" 换行 "(2)"）；重复计数徽标去重（`SQL (2)` 不再额外显示 badge 2）。
- **修复窄屏下无法查看/操作**：工具栏结构改为「左侧 logo+性能指标｜中间 `.trace-tabs` 横向可滚动（`min-width:0; overflow-x:auto`）｜右侧固定操作区（关闭按钮，`flex-shrink:0; margin-left:auto`）」；在 1024/768/560/400px 宽度下关闭按钮始终在视口内，tabs 可横向滚动；窄屏隐藏性能指标与 logo 文案为 tabs 让位。
> v1.2.7 起已移除「折叠/展开内容区」按钮（`#trace-panel-toggle`）及相关逻辑，只保留关闭按钮；面板显隐由右下角悬浮图标与关闭按钮/ESC 控制。
- **样式/细节优化**：内容区、代码块、JSON/SQL 块统一 `max-width:100%; min-width:0` 防止横向溢出；自定义滚动条；`trace.css` 与 `trace.css`/`trace.js` heredoc 回退路径同步支持 `expanded` 消息；「复制」双击反馈与非安全上下文回退保持一致。

### v1.2.5 — 错误页白名单与调试面板交互修复

- **错误页来源严格白名单**（新增 `EnvHelper::resolveErrorView()` 单一入口）：只允许渲染本包视图 `trace::error`（及宿主 `vendor:publish --tag=trace-views` 发布的 `trace::errors.*` 覆盖视图）与宿主通过 `php artisan vendor:publish --tag=laravel-errors` 发布的 `errors::{code}` / `errors::{N}xx`（`resources/views/errors/`）。框架内置 `vendor/laravel/.../Exceptions/views` 兜底目录、任意自定义视图（含 `custom_error_view` 指向的外部视图）、Symfony `ErrorHandler` 错误页一律不渲染，逐级回退到本包内置深蓝兜底模板。
- **统一接入白名单**：`respView()`、`TraceExceptionHandler`、`CustomExceptionHandler`、`FallbackExceptionHandler`、`EmergencyRenderer`、`BootErrorHandler`、`ExceptionNotifyTrait` 及 `debug()` 的错误页渲染全部走 `EnvHelper::resolveErrorView()`，删除分散的 `trace::fatal` / `trace::emergency` / `trace::errors.unified|error|generic` 等第三方候选。
- **Laravel errors 命名空间自动注册**：`EnvHelper::ensureLaravelErrorViewNamespace()` 复用 `Illuminate\Foundation\Exceptions\RegisterErrorViewPaths`（正确调用 `__invoke()`，`new` 不会执行），使宿主发布的 `errors::` 视图在 Trace 接管渲染时也能被找到；并区分宿主发布的 `resources/views/errors/` 与框架内置目录，前者优先。
- **修复 TraceExceptionHandler 未安装**：Laravel 13 默认启用 Collision 时，`hasCustomExceptionHandler()` 误把 `NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler` 当作宿主自定义处理器，导致 Trace 从不包裹 ExceptionHandler，异常直接落到 Laravel 默认渲染（内部依赖 Symfony `HtmlErrorRenderer`）。改为解包透明包装器后识别内部 `Illuminate\Foundation\Exceptions\Handler`，正确安装 `TraceExceptionHandler`。
- **修复展开/收起时报 `Cannot read properties of undefined (reading 'writeText')`**：`panel.blade.php` 双击复制在非安全上下文（http 站点 / 沙箱 iframe）下 `navigator.clipboard` 为 `undefined`。改为先检测 `navigator.clipboard && navigator.clipboard.writeText`，不可用时回退 textarea + `execCommand('copy')`；iframe 标签补充 `allow="clipboard-write"`。
- **配置说明更新**：`config/trace.php` 中 `custom_error_view` 注明仅接受 `trace::errors.*` 白名单形式，其余视图名忽略。

### v1.2.4 — Laravel 优先 / DRY 精简与缺陷修复

- **不再重复造轮子**：视图命名空间完全交由 `ServiceProvider::loadViewsFrom()`（内置 `resources/views/vendor/trace` 覆盖，删除手写 `prependNamespace`）；配置默认值交由 `mergeConfigFrom()`（宿主未发布 `config/trace.php` 也能读到默认值）；删除多余 `routes/trace.php`（`loadRoutesFrom` 与 `RouteServiceProvider` 重复注册，且资源路由不应挂 `web` 中间件组，改为 `throttle:60,1`）。
- **异常语义让位 Laravel**：`TraceExceptionHandler` / `CustomExceptionHandler` 对 `ValidationException`（422 + errors）、`AuthenticationException`（登录重定向/401）、`AuthorizationException`、所有 `HttpExceptionInterface` 交还 Laravel 原生处理器渲染，不再吞掉框架契约字段。
- **统一入口（DRY）**：新增 `EnvHelper::config()/requestId()/relativePath()/homeUrl()/memoryLimitBytes()` 与 `JsonRenderer::encode()`；`ErrorCatalog` 新增 `statusForException()/isValidHttpStatus()`；各 Trait / 处理器删除重复的 `generateRequestId`、`isDebugMode`、`getFilePath`、`getRelativePath`、内存限制解析、JSON 编码、`isAjaxRequest`、状态码 match 表。
- **缺陷修复**：
  - `initError()` 中 `setError()` 的递归守卫顺序错误导致 `initError → setError → initError` 无限递归（挂起）。
  - `ExceptionTrait::writeLog()` 删除向请求参数写 `log_already_recorded`（可被用户参数伪造、污染输入），改为 Laravel `Log` 优先 + `error_log` 兜底，日志不再静默丢失。
  - `resolveHomeUrl()` 中 `trace.home_url` 先读后无条件被 `url('/')` 覆盖导致配置恒不生效，已修正并统一 `EnvHelper::homeUrl()`。
  - `BootErrorHandler::hasIntercepted()` 语义错误（初始化即返回 true，导致阻止兜底）改为“已实际渲染”标记；视图渲染失败回退深蓝模板。
  - `respView()` 删除重复死方法 `renderFallbackHtml` / `renderInlineFallback`，合并 3 处重复视图数据构造。
  - `bootstrap.php` 删除未使用变量与 CLI 下错误关闭 `display_errors` 的问题（CLI 不再抑制错误显示）。
- **精简**：删除 `CustomExceptionHandler::registerDeferredHandler`（从未被调用）、`getErrorEmoji()` / `getErrorTitle()` 等死方法、`FallbackExceptionHandler::getHttpCode` 重复映射、`errorTypeToHttpCode` 冗余 match。

### v1.2.3 — 模板与逻辑分层重构

- **HTML/CSS/JS 全部移出 PHP**：新增 `src/Resources/views/errors/` 模板（`fallback.html`、`fallback-minimal.html`、`loop-guard.html`）与 `src/Resources/views/partials/` 片段（动态面板/SQL 分组/文件链接/空态/JSON 箭头/Tab），以及 `src/Resources/css/parent-iframe.css`、`src/Resources/js/parent-iframe.js`、`iframe-reporter.js`。PHP 中不再内嵌 heredoc 模板，统一经 `TemplateRenderer` 用 `{{ key }}` 占位替换。
- **新增基础设施**：`Helpers\TemplateRenderer`（零依赖模板渲染+路径穿越校验）、`Helpers\ErrorPageRenderer`（统一错误页模板入口）、`Helpers\EnvHelper`（统一 `isDebug()`/`isProduction()`/`muteErrors()`）、`ErrorCatalog`（状态码标题/友好提示/表情/归一化单一来源）、`Helpers\EmergencyLogger`（日志写入与保留期清理，从 `EmergencyRenderer` 拆出）。
- **消除重复实现**：各处理器/渲染器统一委托 `ErrorCatalog` 与 `EnvHelper`；`ExceptionCodeTrait` 删除重复 codeMap/emoji 表；`TraceResponseTrait` 抽出 `wrapInlineScript`/`wrapInlineStyle`/`renderDynamicFragment` 并统一资源读取。
- **稳健性**：`bootstrap.php` 模板渲染零依赖兜底；`AppEndTrait` 去除 Facade 依赖改用 Symfony Response；`EmergencyLogger` 不再向包自身目录写入日志；`TemplateRenderer` 剥离 Blade 注释避免泄露。

### v1.2.2 — 错误提示页统一为深蓝科技风

- 兜底错误页视觉与 `yoc/resources/views/errors/error.html` 保持一致：深蓝科技底色 `#0b1a2b`、流动光斑、缓慢旋转网格、四角描边毛玻璃卡片、柔光脉冲主文案、操作按钮（返回首页/刷新页面）。
- 新增单一模板实现 `EmergencyRenderer::buildDeepBlueFallbackHtml()`（零外部依赖、全量 HTML 转义），供全部兜底路径复用，避免多份模板漂移。
- 接入范围：`ExceptionCodeTrait::renderInlineFallbackResponse()` / `renderInlineFallback()`、`EmergencyRenderer::makeResponse()/render()/renderFallback()`、`bootstrap.php::_t_render()`、`FallbackExceptionHandler::renderMinimalError()/lastResortOutput()`、`InfiniteLoopGuard::getMinimalErrorHtml()`、`ExceptionNotifyTrait::lastResortOutput()`。
- 低内存/极简路径（`renderMinimalError`、`InfiniteLoopGuard`）使用同风格静态版本（无动画与模糊），保证极限场景下仍一致且低开销。
- 修复：`ExceptionCodeTrait` 缺少 `resolveHomeUrl()` 方法、`EmergencyRenderer::$obFloor` 未声明、`FallbackExceptionHandler` 极简模板缺少标题映射方法。

### v1.2.1 — PHP 8.6+ / Laravel 13 兼容与全面加固

- PHP 8.6+ 兼容：异常 `getCode()` 可能为 string（自定义异常、PDOException 等），
  `setStatusCode / isSystemException / getExceptionHash / normalizeHttpCode` 全部统一归一化为 int，
  修复 `Cannot assign string to property zxf\Trace\Handle::$code of type int`。
- 修复 `Handle::output()` 中 `$request` 被 `getRequestInfo()` 复用覆盖的缺陷（导致最终请求对象为数组）。
- `TraceExceptionHandler::doRender()` 与 `CustomExceptionHandler::handleExceptionRender()` 异常兜底改为返回 `Response`（不再 `exit(1)`）。
- `CustomExceptionHandler` 兼容 Laravel 13 `Exceptions` 配置：延迟解析容器内 `trace` 实例，补齐 `report` 回调注册。
- `RouteServiceProvider` 不再继承 Laravel 11+ 已移除的 `Foundation\RouteServiceProvider`，资源路由改用原生 `ServiceProvider + boot()`。
- `AssetController::serve()` 改用 `BinaryFileResponse`，弱化容器/ResponseFactory 依赖，支持 ETag/304 与路径穿越防护。
- SQL 绑定替换改为按 SQL 词法状态机替换（跳过字符串字面量内的 `?`），数组/日期/对象绑定安全转义，
  PDO 取事件自身连接，修复多连接串库与字符串截断问题。
- ViewCollector 修正 Laravel composing 事件参数签名；ModelCollector / RouteCollector 去除对已移除 macro 与默认值的依赖。
- 视图安全：error/debug 页 escape `title/home_url/editor`，`contact_url` 仅允许 http(s)/mailto/tel，错误行代码转义 ENT_SUBSTITUTE。
- 视图保护 `ViewGuard` 修复内部调用判定（外部访问 `trace::panel` 返回 false）；`canUseBladeViews()` 修正为检查实际视图 `trace::panel`。
- `TraceMiddleware`：`$handle === null` 属性未定义修复、`terminate()` 清理当前请求并重置状态、仅 HTML GET 响应注入。
- `AppEndTrait`：shutdown 钩子增加正常链路标记与 `headers_sent` 保护，避免重复输出响应；容器支持自定义 end handler 注入。
- `bootstrap.php`：CLI 下不再 `set_exception_handler/set_error_handler` 与 fork 子进程；非关键警告不覆盖异常状态；
  清理输出缓冲保留宿主层级；`_t_render` 恢复显示设置、修复 CSS `all:unset` 误伤链接。
- `EmergencyRenderer`：新增 `makeResponse()`（不直接 echo/header）；视图兜底 HTML 全量转义；日志目录仅允许 storage/logs 内；
  实现 `retention_days` 过期日志清理；`isDebugMode()` 优先读取 config。
- `FallbackExceptionHandler`：引导阶段归入 EmergencyRenderer；`isLaravelHandlerActive()` 先判断框架就绪与 Trace 渲染状态。
- 性能与稳定性：InfiniteLoopGuard 输出缓冲保留基础层级、PerformanceMonitor 活跃计时器上限；
  PerformanceMonitor/InfiniteLoopGuard 增加上限保护；helpers 的 `format_param` 支持 Stringable、`set_protected_attr` 支持静态属性；`preload.php` 覆盖全部核心文件。

### v3.0.0 — 全面重写

- 🚨 **5 级异常拦截体系** — 覆盖全部 39 种 test_trace.php 场景
- 💥 **进程隔离** — `pcntl_fork` 捕获 SIGSEGV/SIGABRT/SIGKILL
- ⚡ **零依赖引导** — `bootstrap.php` 内联全部逻辑，不依赖类加载
- 🧠 **智能错误分类** — 13 种分类自动匹配，精确修复建议
- 🎨 **全新 UI** — 毛玻璃卡片、动态渐变、星星/气泡/光晕动画
- 🔒 **生产安全** — 堆栈/文件路径仅调试模式显示
- 📞 **联系我们按钮** — 可配置，支持 Laravel config 和环境变量
- 💾 **192KB 内存预留** — shutdown 释放供渲染
- 🔧 **关键警告立即渲染** — E_WARNING 资源耗尽不等待 shutdown

### v2.2.0 — 异常处理增强

- 四层异常保护机制
- EmergencyRenderer 零依赖渲染
- SafeStorage 安全存储
- FallbackExceptionHandler 兜底

### v2.1.0 — 性能优化

- 配置缓存
- Opcache 预加载
- 前端 DOM 缓存

### v2.0.0 — 首发

- SQL 智能分组
- trace() 调试函数
- 响应式调试面板

## 许可证

MIT License

## 联系方式

- 官网: http://www.yoc.cn
