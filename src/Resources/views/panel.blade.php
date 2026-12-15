{{--
    Trace 调试面板 - 仅限内部使用

    重要：此视图仅供 Trace 扩展包内部调用
    使用 CSS 隔离技术防止外部样式干扰

    交互约定（原始行为）：
    - 默认只显示右下角悬浮图标（#trace-panel-fab），点击后才展开调试面板
    - 关闭按钮 / ESC 收起面板，回到右下角悬浮图标
    - 面板高度占满 iframe 视口，内容区自行滚动（内容少时不留空白）
--}}
<style id="trace-panel-styles">
/* ===== 基础重置（iframe 隔离环境，无需 all:initial） ===== */
#trace-debug-panel,
#trace-debug-panel *,
#trace-debug-panel *::before,
#trace-debug-panel *::after {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

/* ===== 右下角悬浮触发按钮（默认显示；点击后展开面板） ===== */
#trace-panel-fab {
    position: fixed;
    right: 0;
    bottom: 0;
    width: 80px;
    height: 20px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    border: 1px solid rgba(255, 215, 0, 0.75);
    border-radius: 6px 0 0 6px;
    background: linear-gradient(135deg, #eb4432 0%, #ff6b6b 100%);
    color: #ffd700;
    cursor: pointer;
    z-index: 2147483647;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    font-size: 12px;
    font-weight: 700;
    line-height: 1;
    box-shadow: -2px -2px 8px rgba(0, 0, 0, 0.3);
    padding: 0;
    margin: 0;
    transition: width .2s ease, height .2s ease, background .2s ease;
}
#trace-panel-fab:hover {
    width: 88px;
    height: 22px;
    background: linear-gradient(135deg, #ff6b6b 0%, #ff8787 100%);
}
#trace-panel-fab svg {
    width: 14px;
    height: 14px;
    flex-shrink: 0;
}
#trace-panel-fab .trace-fab-text {
    letter-spacing: 0.3px;
}

/* ===== 面板容器 ===== */
#trace-debug-panel {
    position: relative;
    z-index: 2147483646 !important;
    font-size: 14px;
    line-height: 1.5;
    color: #e2e8f0;
    display: flex;
    flex-direction: column;
    width: 100%;
    height: 100vh;
    min-height: 0;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif !important;
}

/* 默认隐藏：不写内联 display，改用 class，保证展开时是 CSS 的 display:flex（否则 flex 列布局会失效） */
#trace-debug-panel.trace-panel-hidden {
    display: none;
}

/* ===== 工具栏 ===== */
#trace-debug-panel .trace-toolbar {
    flex: 0 0 auto;
    background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%) !important;
    border-top: 1px solid rgba(102, 126, 234, 0.3);
    margin: 0;
    padding: 0 10px 0 14px;
    height: 44px;
    display: flex;
    align-items: center;
    gap: 10px;
    box-shadow: 0 -4px 20px rgba(0, 0, 0, 0.3);
    min-width: 0;
    box-sizing: border-box;
}

#trace-debug-panel .trace-toolbar-left {
    display: flex;
    align-items: center;
    gap: 14px;
    flex-shrink: 0;
}

#trace-debug-panel .trace-logo {
    display: flex;
    align-items: center;
    gap: 7px;
    font-weight: 700;
    font-size: 14px;
    color: #667eea;
    white-space: nowrap;
    letter-spacing: 0.5px;
}

#trace-debug-panel .trace-logo svg {
    width: 18px;
    height: 18px;
    color: #667eea;
    flex-shrink: 0;
}

#trace-debug-panel .trace-stats {
    display: flex;
    align-items: center;
    gap: 12px;
}

#trace-debug-panel .trace-stat {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 12px;
    color: #a0aec0;
    white-space: nowrap;
}

#trace-debug-panel .trace-stat svg {
    width: 13px;
    height: 13px;
    flex-shrink: 0;
}

#trace-debug-panel .trace-stat-value {
    color: #68d391;
    font-weight: 600;
}

#trace-debug-panel .trace-stat-value.warning {
    color: #f6e05e;
}

#trace-debug-panel .trace-stat-value.error {
    color: #fc8181;
}

/* ===== 标签页：横向可滚动，永不换行；右侧操作按钮固定可见 ===== */
#trace-debug-panel .trace-tabs-wrap {
    position: relative;
    display: flex;
    align-items: center;
    flex: 1 1 auto;
    min-width: 0;
    height: 44px;
}

#trace-debug-panel .trace-tabs {
    display: flex;
    align-items: stretch;
    gap: 2px;
    flex: 1 1 auto;
    min-width: 0;
    height: 44px;
    overflow-x: auto;
    overflow-y: hidden;
    /* 溢出时显示细滚动条，鼠标用户也能拖（不溢出时由 is-overflowing 类隐藏） */
    scrollbar-width: thin;
    scrollbar-color: rgba(102, 126, 234, 0.55) transparent;
    /* 不用 scroll-behavior:smooth：平滑会让 scrollLeft 写入后短时读回旧值、拖拽/定位回弹 */
    scroll-behavior: auto;
    overscroll-behavior-x: contain;
    -webkit-overflow-scrolling: touch;
    /* 静态禁止选中文本：拖拽 mousedown 不能 preventDefault（会导致 click 落到容器上） */
    user-select: none;
    -webkit-user-select: none;
}
#trace-debug-panel .trace-tabs::-webkit-scrollbar {
    height: 4px;
}
#trace-debug-panel .trace-tabs::-webkit-scrollbar-track {
    background: transparent;
}
#trace-debug-panel .trace-tabs::-webkit-scrollbar-thumb {
    background: rgba(102, 126, 234, 0.55);
    border-radius: 2px;
}
#trace-debug-panel .trace-tabs::-webkit-scrollbar-thumb:hover {
    background: rgba(102, 126, 234, 0.85);
}
/* 未溢出时隐藏滚动条（保持无滚动条的干净外观） */
#trace-debug-panel .trace-tabs:not(.is-overflowing) {
    scrollbar-width: none;
}
#trace-debug-panel .trace-tabs:not(.is-overflowing)::-webkit-scrollbar {
    display: none;
}

/* 溢出时左右渐隐提示：表明可水平滚动（滚动到两端时对应一侧渐隐消失由 JS 切 class 控制） */
#trace-debug-panel .trace-tabs.is-overflowing {
    -webkit-mask-image: linear-gradient(to right, transparent 0, #000 22px, #000 calc(100% - 22px), transparent 100%);
    mask-image: linear-gradient(to right, transparent 0, #000 22px, #000 calc(100% - 22px), transparent 100%);
}
#trace-debug-panel .trace-tabs.at-start {
    -webkit-mask-image: linear-gradient(to right, #000 0, #000 calc(100% - 22px), transparent 100%);
    mask-image: linear-gradient(to right, #000 0, #000 calc(100% - 22px), transparent 100%);
}
#trace-debug-panel .trace-tabs.at-end {
    -webkit-mask-image: linear-gradient(to right, transparent 0, #000 22px, #000 100%);
    mask-image: linear-gradient(to right, transparent 0, #000 22px, #000 100%);
}
#trace-debug-panel .trace-tabs.at-start.at-end {
    -webkit-mask-image: none;
    mask-image: none;
}

/* 溢出时的左右滚动按钮（点击滚动一屏；滚到端点时对应按钮置灰） */
#trace-debug-panel .trace-tabs-nav {
    display: none;
    align-items: center;
    justify-content: center;
    width: 18px;
    height: 44px;
    flex-shrink: 0;
    border: none;
    background: transparent;
    color: #8b949e;
    cursor: pointer;
    padding: 0;
    line-height: 1;
    transition: color 0.2s ease, opacity 0.2s ease;
    z-index: 2;
}
#trace-debug-panel .trace-tabs-nav svg {
    width: 13px;
    height: 13px;
    pointer-events: none;
}
#trace-debug-panel .trace-tabs-wrap.is-overflowing .trace-tabs-nav {
    display: inline-flex;
}
#trace-debug-panel .trace-tabs-nav:hover {
    color: #e2e8f0;
}
#trace-debug-panel .trace-tabs-nav.is-disabled,
#trace-debug-panel .trace-tabs-nav.is-disabled:hover {
    opacity: 0.25;
    cursor: default;
    color: #8b949e;
}

/* 鼠标按住拖动时的光标反馈（文本选中由 .trace-tabs 静态 user-select:none 禁止） */
#trace-debug-panel .trace-tabs.is-dragging {
    cursor: grabbing;
}

#trace-debug-panel .trace-tab {
    padding: 0 12px;
    height: 44px;
    font-size: 12px;
    font-weight: 600;
    color: #a0aec0;
    background: transparent;
    border: none;
    border-bottom: 2px solid transparent;
    cursor: pointer;
    transition: color 0.2s ease, background 0.2s ease, border-color 0.2s ease;
    letter-spacing: 0.3px;
    white-space: nowrap;
    flex-shrink: 0;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    box-sizing: border-box;
}

#trace-debug-panel .trace-tab:hover {
    color: #e2e8f0;
    background: rgba(255, 255, 255, 0.05);
}

#trace-debug-panel .trace-tab.active {
    color: #667eea;
    border-bottom-color: #667eea;
    background: rgba(102, 126, 234, 0.1);
}

#trace-debug-panel .trace-tab-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    background: rgba(102, 126, 234, 0.3);
    color: #667eea;
    border-radius: 9px;
    font-size: 10px;
    font-weight: 700;
    line-height: 1;
    flex-shrink: 0;
}

/* ===== 工具栏右侧操作按钮：固定可见，不被 tabs 挤出视口 ===== */
#trace-debug-panel .trace-toolbar-actions {
    display: flex;
    align-items: center;
    gap: 4px;
    flex-shrink: 0;
    margin-left: auto;
}

#trace-debug-panel .trace-action-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    border-radius: 6px;
    border: 1px solid transparent;
    background: transparent;
    color: #a0aec0;
    cursor: pointer;
    padding: 0;
    line-height: 1;
    transition: color 0.2s ease, background 0.2s ease, border-color 0.2s ease;
    flex-shrink: 0;
}
#trace-debug-panel .trace-action-btn:hover {
    color: #e2e8f0;
    background: rgba(255, 255, 255, 0.08);
    border-color: rgba(102, 126, 234, 0.3);
}
#trace-debug-panel .trace-action-btn svg {
    width: 15px;
    height: 15px;
}
#trace-debug-panel .trace-action-btn.trace-action-close:hover {
    color: #fc8181;
    background: rgba(252, 129, 129, 0.15);
    border-color: rgba(252, 129, 129, 0.3);
}

/* ===== 内容区域：撑满剩余高度，内容少时不露空白，内容多时内部滚动 ===== */
#trace-debug-panel .trace-content {
    display: none;
    flex: 1 1 auto;
    min-height: 0;
    background: #0d1117;
    border-top: 1px solid #30363d;
    overflow-y: auto;
    overflow-x: hidden;
}

#trace-debug-panel .trace-content.active {
    display: block;
}

#trace-debug-panel .trace-content-inner {
    padding: 10px 16px;
}

/* ===== 数据列表 ===== */
#trace-debug-panel .trace-list {
    list-style: none;
}

#trace-debug-panel .trace-list-item {
    padding: 10px 0;
    border-bottom: 1px solid #21262d;
    display: flex;
    align-items: flex-start;
    gap: 15px;
}

#trace-debug-panel .trace-list-item:last-child {
    border-bottom: none;
}

/* 通用数据项弹性行容器：保证 label + right（无 json-string-content 中间列）时右列贴右 */
#trace-debug-panel .trace-item-row {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    flex-wrap: nowrap;
    width: 100%;
    box-sizing: border-box;
    min-width: 0;
}

#trace-debug-panel .trace-item-row .json-right {
    margin-left: auto;
}

#trace-debug-panel .trace-label {
    flex-shrink: 0;
    width: 120px;
    font-size: 12px;
    color: #8b949e;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

#trace-debug-panel .trace-value {
    flex: 1;
    font-size: 13px;
    color: #e6edf3;
    word-break: break-all;
    min-width: 0;
}

/* ===== JSON Label/Value 通用样式（兼容动态渲染） ===== */
#trace-debug-panel .json-label {
    flex-shrink: 0;
    min-width: 180px;
    font-size: 12px;
    color: #8b949e;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    word-break: break-word;
}

#trace-debug-panel .json-label a {
    color: #7f9cf5;
    text-decoration: none;
    font-size: 13px;
}

#trace-debug-panel .json-label a:hover {
    color: #a78bfa;
    text-decoration: underline;
}

/* Route 标签页：控制器文件 / 路由文件 标签视觉区分 */
#trace-debug-panel .json-label.label-controller-file {
    color: #7f9cf5;
    font-weight: 600;
}

#trace-debug-panel .json-label.label-route-file {
    color: #50c878;
    font-weight: 600;
}

#trace-debug-panel .json-right {
    width: 116px;
    flex-shrink: 0;
    display: flex;
    flex-direction: row;
    flex-wrap: nowrap;
    justify-content: flex-end;
    align-items: center;
    gap: 4px;
    font-size: 12px;
    color: #58a6ff;
    margin-left: auto;
    text-align: right;
    white-space: nowrap;
}

#trace-debug-panel .json-string-content {
    flex: 1;
    min-width: 0;
    font-size: 13px;
    color: #e6edf3;
    word-break: break-all;
}

/* Models Tab：中间内容区固定 100px 宽，flex 收缩为固定基值 */
#trace-debug-panel .trace-content[data-content="models"] .json-string-content {
    width: 100px;
    flex: 0 0 100px;
    max-width: 100px;
}

/* Models Tab：标签列在内容固定 100px 时自动撑满剩余宽度，避免右侧留白 */
#trace-debug-panel .trace-content[data-content="models"] .json-label {
    flex: 1 1 auto;
}

/* IDE 编辑器文件链接（phpdebugbar-link） */
#trace-debug-panel .json-string-content .phpdebugbar-link {
    color: #7f9cf5;
    text-decoration: none;
    font-size: inherit;
    transition: color 0.2s ease, background 0.2s ease;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 8px;
    background: rgba(102, 126, 234, 0.08);
    border-radius: 4px;
    white-space: nowrap;
}

#trace-debug-panel .json-string-content .phpdebugbar-link:hover {
    color: #a78bfa;
    text-decoration: none;
    background: rgba(102, 126, 234, 0.18);
}

#trace-debug-panel .json-string-content .phpdebugbar-link::before {
    content: '📄';
    font-size: 11px;
    flex-shrink: 0;
}

/* ===== JSON 展开/折叠 ===== */
#trace-debug-panel .json-arrow-pre-wrapper {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    flex: 1;
    min-width: 0;
}

/* 内嵌箭头（与文件路径同行时） */
#trace-debug-panel .json-arrow-pre-wrapper-inline {
    flex: 0 1 auto !important;
}

#trace-debug-panel .json-arrow {
    cursor: pointer;
    color: #8b949e;
    font-size: 12px;
    user-select: none;
    transition: transform 0.2s ease;
    flex-shrink: 0;
    line-height: 1.6;
    padding-top: 2px;
}

#trace-debug-panel .json-arrow:hover {
    color: #e2e8f0;
}

#trace-debug-panel .json-arrow.expanded {
    transform: rotate(90deg);
}

#trace-debug-panel pre.json {
    font-family: 'JetBrains Mono', 'Fira Code', Consolas, Monaco, monospace !important;
    font-size: 12px;
    line-height: 1.6;
    color: #e6edf3;
    margin: 0;
    white-space: pre-wrap;
    word-break: break-all;
    display: none;
    background: #161b22;
    padding: 12px;
    border-radius: 6px;
    border: 1px solid #30363d;
    overflow-x: auto;
    max-width: 100%;
    min-width: 0;
}

#trace-debug-panel pre.json.show {
    display: block;
}

/* ===== SQL 分组 ===== */
#trace-debug-panel .sql-group {
    margin: 8px 0;
    border-radius: 8px;
    overflow: hidden;
    border: 1px solid #30363d;
}

#trace-debug-panel .sql-group-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 16px;
    cursor: pointer;
    user-select: none;
    transition: background 0.2s ease;
}

#trace-debug-panel .sql-group-header:hover {
    background: rgba(255, 255, 255, 0.03);
}

#trace-debug-panel .sql-group-title {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    color: #e2e8f0;
}

#trace-debug-panel .sql-group-count {
    font-size: 11px;
    color: #8b949e;
    background: rgba(255, 255, 255, 0.06);
    padding: 2px 8px;
    border-radius: 10px;
}

#trace-debug-panel .sql-group-toggle {
    font-size: 10px;
    color: #8b949e;
    transition: transform 0.2s ease;
}

#trace-debug-panel .sql-group.collapsed .sql-group-toggle {
    transform: rotate(-90deg);
}

#trace-debug-panel .sql-group.collapsed .sql-group-content {
    display: none;
}

#trace-debug-panel .sql-group-content {
    padding: 0;
    list-style: none;
}

#trace-debug-panel .sql-group-content li {
    padding: 10px 16px;
    border-top: 1px solid #21262d;
    font-size: 12px;
    display: flex;
    align-items: center;
    gap: 12px;
}

#trace-debug-panel .sql-group-cache .sql-group-header { background: rgba(102, 126, 234, 0.1); }
#trace-debug-panel .sql-group-session .sql-group-header { background: rgba(240, 147, 251, 0.1); }

/* ===== 代码块 ===== */
#trace-debug-panel .trace-code-block {
    background: #161b22;
    border: 1px solid #30363d;
    border-radius: 8px;
    padding: 16px;
    margin-top: 8px;
    overflow-x: auto;
    max-width: 100%;
}

#trace-debug-panel .trace-code-block pre {
    font-family: 'JetBrains Mono', 'Fira Code', Consolas, Monaco, monospace !important;
    font-size: 12px;
    line-height: 1.6;
    color: #e6edf3;
    margin: 0;
    white-space: pre-wrap;
    word-break: break-all;
}

#trace-debug-panel .trace-code-block code {
    font-family: inherit;
    color: #e6edf3;
}

/* 错误行高亮 */
#trace-debug-panel .error-line-code {
    background-color: rgba(248, 81, 73, 0.15);
    color: #f85149;
    display: block;
    border-left: 3px solid #f85149;
    padding-left: 13px;
    margin-left: -16px;
    font-weight: 600;
}

/* ===== JSON 显示 ===== */
#trace-debug-panel .trace-json {
    font-family: 'JetBrains Mono', 'Fira Code', Consolas, Monaco, monospace !important;
    font-size: 12px;
    line-height: 1.6;
    color: #e6edf3;
}

#trace-debug-panel .trace-json-key {
    color: #7ee787;
}

#trace-debug-panel .trace-json-string {
    color: #a5d6ff;
}

#trace-debug-panel .trace-json-number {
    color: #79c0ff;
}

#trace-debug-panel .trace-json-boolean {
    color: #ff7b72;
}

/* ===== SQL 显示 ===== */
#trace-debug-panel .trace-sql {
    font-family: 'JetBrains Mono', 'Fira Code', Consolas, Monaco, monospace !important;
    font-size: 12px;
    line-height: 1.6;
    color: #e6edf3;
    background: #161b22;
    border: 1px solid #30363d;
    border-radius: 8px;
    padding: 16px;
    margin-top: 8px;
    overflow-x: auto;
    max-width: 100%;
}

#trace-debug-panel .trace-sql-keyword {
    color: #ff7b72;
    font-weight: 600;
}

#trace-debug-panel .trace-sql-string {
    color: #a5d6ff;
}

#trace-debug-panel .trace-sql-number {
    color: #79c0ff;
}

/* ===== 模型操作标记 ===== */
#trace-debug-panel .model-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 10px;
    font-size: 10px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.3px;
}

#trace-debug-panel .model-badge-query {
    background: rgba(104, 211, 145, 0.15);
    color: #68d391;
}

#trace-debug-panel .model-badge-write {
    background: rgba(246, 135, 179, 0.15);
    color: #f687b3;
}

#trace-debug-panel .model-badge-mixed {
    background: rgba(250, 112, 154, 0.15);
    color: #fa709a;
}

#trace-debug-panel .model-badge-ref {
    background: rgba(160, 174, 192, 0.15);
    color: #a0aec0;
}

/* ===== 空状态提示 ===== */
#trace-debug-panel .trace-empty-state {
    text-align: center;
    padding: 40px 20px;
}

#trace-debug-panel .trace-empty-title {
    color: #a0aec0;
    font-size: 14px;
    margin-bottom: 8px;
}

#trace-debug-panel .trace-empty-tips {
    color: #718096;
    font-size: 12px;
}

/* ===== 视图文件链接 ===== */
#trace-debug-panel .view-file-link {
    display: flex;
    align-items: center;
    gap: 6px;
}

/* ===== 滚动条美化 ===== */
#trace-debug-panel .trace-content::-webkit-scrollbar { width: 10px; }
#trace-debug-panel .trace-content::-webkit-scrollbar-track { background: #0d1117; }
#trace-debug-panel .trace-content::-webkit-scrollbar-thumb {
    background: #30363d;
    border-radius: 5px;
    border: 2px solid #0d1117;
}
#trace-debug-panel .trace-content::-webkit-scrollbar-thumb:hover { background: #484f58; }

/* ===== 响应式（窄屏：tabs 横向滚动、按钮固定可见） ===== */
@media (max-width: 768px) {
    #trace-debug-panel .trace-toolbar { gap: 8px; padding: 0 6px 0 8px; }
    #trace-debug-panel .trace-toolbar-left { gap: 8px; }
    #trace-debug-panel .trace-stats { gap: 8px; }
    #trace-debug-panel .trace-logo { font-size: 12px; }
    #trace-debug-panel .trace-logo svg { width: 15px; height: 15px; }
    #trace-debug-panel .trace-tab { padding: 0 9px; font-size: 11px; height: 44px; }
    #trace-debug-panel .trace-content-inner { padding: 8px 10px; }
    #trace-debug-panel .json-label { min-width: 120px; font-size: 11px; }
    #trace-debug-panel .json-right { width: 84px; font-size: 11px; }
    #trace-debug-panel .trace-action-btn { width: 26px; height: 26px; }
}

@media (max-width: 560px) {
    #trace-debug-panel .trace-stats { display: none; }
    #trace-debug-panel .trace-logo span { display: none; }
}
</style>

<!-- 右下角悬浮触发按钮（默认显示，点击后展开调试面板） -->
<button type="button" class="trace-fab" id="trace-panel-fab" title="打开 Trace 调试面板 (Ctrl+Shift+D)" aria-label="打开 Trace 调试面板">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M2 12h4l2-7 4 14 2-7h6"></path>
    </svg>
    <span class="trace-fab-text">Trace</span>
</button>

<div id="trace-debug-panel" class="trace-panel-hidden">
    <!-- 工具栏 -->
    <div class="trace-toolbar">
        <div class="trace-toolbar-left">
            <div class="trace-logo">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                    <line x1="8" y1="21" x2="16" y2="21"></line>
                    <line x1="12" y1="17" x2="12" y2="21"></line>
                </svg>
                <span>TRACE</span>
            </div>

            <div class="trace-stats">
                <div class="trace-stat">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"></circle>
                        <polyline points="12 6 12 12 16 14"></polyline>
                    </svg>
                    <span class="trace-stat-value" id="trace-time">0ms</span>
                </div>
                <div class="trace-stat">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"></path>
                    </svg>
                    <span class="trace-stat-value" id="trace-memory">0MB</span>
                </div>
            </div>
        </div>

        <div class="trace-tabs-wrap">
            <button type="button" class="trace-tabs-nav trace-tabs-nav-prev" title="向左滚动 Tab" aria-label="向左滚动 Tab">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="15 18 9 12 15 6"></polyline>
                </svg>
            </button>
            <div class="trace-tabs" role="tablist" tabindex="-1">
                @foreach($tabs ?? [] as $key => $label)
                    @php
                        // label 可能自带 "(n)" 计数（如 "SQL (2)"）；若与 badge 重复则只显示其一，避免 "SQL (2) 2"
                        $tabLabel = (string) $label;
                        $tabBadge = isset($badges[$key]) && $badges[$key] > 0 ? (int) $badges[$key] : 0;
                        $showBadge = $tabBadge > 0 && !preg_match('/\(' . $tabBadge . '\)\s*$/', $tabLabel);
                    @endphp
                    <button type="button" class="trace-tab {{ $loop->first ? 'active' : '' }}" data-tab="{{ $key }}" role="tab" aria-selected="{{ $loop->first ? 'true' : 'false' }}">
                        <span class="trace-tab-text">{{ $tabLabel }}</span>
                        @if($showBadge)
                            <span class="trace-tab-badge">{{ $tabBadge }}</span>
                        @endif
                    </button>
                @endforeach
            </div>
            <button type="button" class="trace-tabs-nav trace-tabs-nav-next" title="向右滚动 Tab" aria-label="向右滚动 Tab">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="9 18 15 12 9 6"></polyline>
                </svg>
            </button>
        </div>

        <div class="trace-toolbar-actions">
            <button type="button" class="trace-action-btn trace-action-close" id="trace-panel-close" title="关闭调试面板 (ESC)" aria-label="关闭调试面板">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="18" y1="6" x2="6" y2="18"></line>
                    <line x1="6" y1="6" x2="18" y2="18"></line>
                </svg>
            </button>
        </div>
    </div>

    <!-- 内容区域 -->
    @foreach($contents ?? [] as $key => $content)
        <div class="trace-content {{ $loop->first ? 'active' : '' }}" data-content="{{ $key }}" role="tabpanel">
            <div class="trace-content-inner">
                {!! $content !!}
            </div>
        </div>
    @endforeach
</div>

<script>
(function() {
    'use strict';

    // 确保只初始化一次
    if (window.tracePanelInitialized) return;
    window.tracePanelInitialized = true;

    const panel = document.getElementById('trace-debug-panel');
    const fab = document.getElementById('trace-panel-fab');
    if (!panel) return;

    const tabs = panel.querySelectorAll('.trace-tab');
    const contents = panel.querySelectorAll('.trace-content');
    const closeBtn = document.getElementById('trace-panel-close');

    // 首次加载：默认不展开面板，只显示右下角悬浮图标（父页面保持 iframe 80x20 折叠态）
    panel.classList.add('trace-panel-hidden');
    if (fab) fab.style.display = 'inline-flex';

    /** 展开整个面板 */
    function openPanel() {
        panel.classList.remove('trace-panel-hidden');
        if (fab) fab.style.display = 'none';
        // 通知父页面切换到展开态（全宽 + 320px）
        try { window.parent.postMessage({_trc:'expanded'}, '*'); } catch(ex) {}
        // 等 iframe 尺寸切换完成后刷新 tabs 溢出状态 & 把激活 tab 滚入视口
        setTimeout(function() {
            updateTabsOverflow();
            scrollTabIntoView(panel.querySelector('.trace-tab.active'));
        }, 60);
    }

    /** 收起整个面板，回到右下角悬浮图标 */
    function closePanel() {
        panel.classList.add('trace-panel-hidden');
        if (fab) fab.style.display = 'inline-flex';
        try { window.parent.postMessage({_trc:'collapsed'}, '*'); } catch(ex) {}
    }

    // 右下角悬浮图标 → 展开面板
    if (fab) {
        fab.addEventListener('click', function(e) {
            e.stopPropagation();
            openPanel();
        });
    }

    // 关闭按钮 → 收起面板，回到右下角图标
    if (closeBtn) {
        closeBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            closePanel();
        });
    }

    // ===== 标签栏：屏幕不够宽时水平滚动 =====
    const tabsBar = panel.querySelector('.trace-tabs');
    const tabsWrap = panel.querySelector('.trace-tabs-wrap');
    const tabsPrev = panel.querySelector('.trace-tabs-nav-prev');
    const tabsNext = panel.querySelector('.trace-tabs-nav-next');

    /** 计算 tabs 栏是否溢出（可横向滚动），并同步两端渐隐提示与滚动按钮状态 */
    function updateTabsOverflow() {
        if (!tabsBar) return;
        const overflow = tabsBar.scrollWidth > tabsBar.clientWidth + 1;
        tabsBar.classList.toggle('is-overflowing', overflow);
        if (tabsWrap) tabsWrap.classList.toggle('is-overflowing', overflow);
        if (overflow) {
            const atStart = tabsBar.scrollLeft <= 1;
            const atEnd = tabsBar.scrollLeft + tabsBar.clientWidth >= tabsBar.scrollWidth - 1;
            tabsBar.classList.toggle('at-start', atStart);
            tabsBar.classList.toggle('at-end', atEnd);
            if (tabsPrev) tabsPrev.classList.toggle('is-disabled', atStart);
            if (tabsNext) tabsNext.classList.toggle('is-disabled', atEnd);
        } else {
            tabsBar.classList.remove('at-start', 'at-end');
            if (tabsPrev) tabsPrev.classList.remove('is-disabled');
            if (tabsNext) tabsNext.classList.remove('is-disabled');
        }
    }

    /** 让当前激活的 tab 完整显示在可视区域内（不改变已切换内容） */
    function scrollTabIntoView(tab) {
        if (!tabsBar || !tab) return;
        const barRect = tabsBar.getBoundingClientRect();
        const tabRect = tab.getBoundingClientRect();
        if (tabRect.left < barRect.left) {
            tabsBar.scrollLeft -= (barRect.left - tabRect.left) + 8;
        } else if (tabRect.right > barRect.right) {
            tabsBar.scrollLeft += (tabRect.right - barRect.right) + 8;
        }
    }

    /** 左右滚动按钮：滚动约一屏（留出边距） */
    function scrollTabsBy(direction) {
        if (!tabsBar) return;
        const step = Math.max(120, Math.round(tabsBar.clientWidth * 0.75));
        tabsBar.scrollLeft += direction * step;
    }

    // 鼠标滚轮在 tabs 栏上转为水平滚动（纵向滚轮 → 水平滚动，便于窄屏浏览被裁切的 tab）
    let suppressClick = false;
    if (tabsBar) {
        tabsBar.addEventListener('scroll', function() { updateTabsOverflow(); }, { passive: true });

        tabsBar.addEventListener('wheel', function(e) {
            if (tabsBar.scrollWidth <= tabsBar.clientWidth + 1) return;
            // 已能横向滚动时，把纵向滚轮增量也用于横向（Shift+滚轮或触控板横向天然可用）
            const delta = Math.abs(e.deltaX) > Math.abs(e.deltaY) ? e.deltaX : e.deltaY;
            if (delta === 0) return;
            tabsBar.scrollLeft += delta;
            e.preventDefault();
        }, { passive: false });

        // 鼠标按住拖动（桌面端没有触摸屏时的横向滑动入口），同时支持按住鼠标滚轮（中键）拖动
        // 注意：mousedown 里不能 preventDefault()，否则浏览器原生拖拽会把 mouseup/click 派发给容器
        // （而不是被按下的 tab），导致 tab 点击失效。文字选中改用 CSS 的 user-select:none 禁止。
        let dragState = null;
        tabsBar.addEventListener('mousedown', function(e) {
            if (tabsBar.scrollWidth <= tabsBar.clientWidth + 1) return;
            // 只响应左键或中键
            if (e.button !== 0 && e.button !== 1) return;
            dragState = { startX: e.clientX, startLeft: tabsBar.scrollLeft, moved: false, button: e.button };
            if (e.button === 0) tabsBar.classList.add('is-dragging');
        });
        document.addEventListener('mousemove', function(e) {
            if (!dragState) return;
            const dx = e.clientX - dragState.startX;
            if (Math.abs(dx) > 3) dragState.moved = true;
            if (dragState.moved) {
                tabsBar.scrollLeft = dragState.startLeft - dx;
                if (dragState.button === 0) e.preventDefault();
            }
        });
        document.addEventListener('mouseup', function() {
            if (!dragState) return;
            const wasDrag = dragState.moved;
            if (dragState.button === 0) tabsBar.classList.remove('is-dragging');
            dragState = null;
            if (wasDrag) {
                // 拖动过就把随后的 click 吞掉，避免误切换 tab（click 在 mouseup 后同一任务派发）
                suppressClick = true;
                setTimeout(function() { suppressClick = false; }, 0);
            }
        });

        // 键盘左右切换时，被裁切的 tab 自动滚动到可视区
        tabsBar.addEventListener('keydown', function(e) {
            if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
            const list = Array.prototype.slice.call(tabs);
            const idx = list.indexOf(document.activeElement);
            if (idx < 0) return;
            const next = list[e.key === 'ArrowRight' ? Math.min(idx + 1, list.length - 1) : Math.max(idx - 1, 0)];
            if (!next) return;
            e.preventDefault();
            next.focus();
            next.click();
        });
    }

    // 左右滚动按钮
    if (tabsPrev) tabsPrev.addEventListener('click', function(e) { e.stopPropagation(); scrollTabsBy(-1); });
    if (tabsNext) tabsNext.addEventListener('click', function(e) { e.stopPropagation(); scrollTabsBy(1); });

    // 标签切换（每个 tab 可键盘聚焦 + 点击后滚动到可视区）
    tabs.forEach(function(tab, index) {
        tab.setAttribute('tabindex', tab.classList.contains('active') ? '0' : '-1');
        tab.addEventListener('click', function() {
            if (suppressClick) return; // 拖拽横向滚动结束后不触发 tab 切换
            const targetTab = this.dataset.tab;
            tabs.forEach(function(t) {
                t.classList.remove('active');
                t.setAttribute('aria-selected', 'false');
                t.setAttribute('tabindex', '-1');
            });
            this.classList.add('active');
            this.setAttribute('aria-selected', 'true');
            this.setAttribute('tabindex', '0');

            contents.forEach(function(c) {
                c.classList.toggle('active', c.dataset.content === targetTab);
            });
            // 切换 tab 后内容区回到顶部，并保证 tab 自身在可视区
            const active = panel.querySelector('.trace-content.active');
            if (active) active.scrollTop = 0;
            scrollTabIntoView(this);
        });
    });

    // 展开面板后计算一次溢出状态，并在窗口尺寸变化时更新
    window.addEventListener('resize', function() { updateTabsOverflow(); scrollTabIntoView(panel.querySelector('.trace-tab.active')); });
    updateTabsOverflow();

    // JSON 展开/折叠（内联 onclick="toggleJson(this)" 与 map/函数共用）
    function toggleJson(arrowElement) {
        if (!arrowElement) return;
        var preElement = arrowElement.nextElementSibling;
        if (!preElement || !preElement.getAttribute) return;

        var originalJson = preElement.getAttribute('data-original');
        if (!originalJson) {
            originalJson = preElement.textContent ? preElement.textContent.trim() : '';
            if (originalJson) preElement.setAttribute('data-original', originalJson);
        }
        if (!originalJson) return;

        var expanded = preElement.classList.contains('show');
        if (expanded) {
            preElement.classList.remove('show');
            arrowElement.textContent = '\u25B6';
            arrowElement.classList.remove('expanded');
            arrowElement.setAttribute('aria-expanded', 'false');
        } else {
            preElement.classList.add('show');
            arrowElement.textContent = '\u25BC';
            arrowElement.classList.add('expanded');
            arrowElement.setAttribute('aria-expanded', 'true');
        }
    }
    window.toggleJson = toggleJson;

    // SQL 分组切换（仅保留委托；json-arrow 已有内联 onclick，避免双触发）
    panel.addEventListener('click', function(e) {
        var sqlHeader = e.target.closest('.sql-group-header');
        if (sqlHeader) {
            var sqlGroup = sqlHeader.closest('.sql-group');
            if (sqlGroup) sqlGroup.classList.toggle('collapsed');
        }
    });

    // 监听父页面命令（iframe 隔离模式下使用）
    window.addEventListener('message', function(e) {
        if (!e.data || typeof e.data._trc !== 'string') return;
        switch (e.data._trc) {
            case 'esc':
            case 'collapsed':
                closePanel();
                break;
            case 'show':
            case 'expanded':
                openPanel();
                break;
        }
    });

    // 键盘快捷键（iframe 内聚焦时仍可响应）
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            if (!panel.classList.contains('trace-panel-hidden')) {
                closePanel();
            }
        }
        // Ctrl+Shift+D 重新打开面板
        if (e.ctrlKey && e.shiftKey && (e.key === 'D' || e.key === 'd')) {
            e.preventDefault();
            openPanel();
        }
    });

    // 复制 JSON 值功能（非安全上下文 navigator.clipboard 为 undefined，需回退 execCommand）
    panel.addEventListener('dblclick', function(e) {
        var jsonValue = e.target.closest('.json-string-content');
        if (!jsonValue) return;
        var text = jsonValue.textContent.trim();
        if (!text) return;

        function copyFeedback() {
            jsonValue.style.backgroundColor = 'rgba(102, 126, 234, 0.2)';
            setTimeout(function() {
                jsonValue.style.backgroundColor = '';
            }, 300);
        }

        try {
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                navigator.clipboard.writeText(text).then(copyFeedback, function() {});
            } else {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0;';
                document.body.appendChild(ta);
                ta.select();
                try { document.execCommand('copy'); } catch (ex) {}
                document.body.removeChild(ta);
                copyFeedback();
            }
        } catch (ex) {}
    });

    // 更新性能数据
    @if(isset($performance))
        const timeEl = document.getElementById('trace-time');
        const memoryEl = document.getElementById('trace-memory');

        @if(isset($performance['time']))
            if (timeEl) timeEl.textContent = @json((string) $performance['time']);
        @endif

        @if(isset($performance['memory']))
            if (memoryEl) memoryEl.textContent = @json((string) $performance['memory']);
        @endif
    @endif
})();
</script>
