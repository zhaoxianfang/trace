{{--
    Trace 调试面板 - 仅限内部使用
    
    重要：此视图仅供 Trace 扩展包内部调用
    使用 CSS 隔离技术防止外部样式干扰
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
#trace-debug-panel {
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
}

/* ===== 面板容器 ===== */
#trace-debug-panel {
    position: relative;
    z-index: 999999 !important;
    font-size: 14px;
    line-height: 1.5;
    color: #e2e8f0;
}

/* ===== 工具栏 ===== */
#trace-debug-panel .trace-toolbar {
    background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%) !important;
    border-top: 1px solid rgba(102, 126, 234, 0.3);
    padding: 0 20px;
    height: 44px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    box-shadow: 0 -4px 20px rgba(0, 0, 0, 0.3);
}

#trace-debug-panel .trace-toolbar-left {
    display: flex;
    align-items: center;
    gap: 20px;
}

#trace-debug-panel .trace-logo {
    display: flex;
    align-items: center;
    gap: 8px;
    font-weight: 700;
    font-size: 15px;
    color: #667eea;
}

#trace-debug-panel .trace-logo svg {
    width: 20px;
    height: 20px;
    color: #667eea;
}

#trace-debug-panel .trace-stats {
    display: flex;
    align-items: center;
    gap: 20px;
}

#trace-debug-panel .trace-stat {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    color: #a0aec0;
}

#trace-debug-panel .trace-stat svg {
    width: 14px;
    height: 14px;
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

/* ===== 标签页 ===== */
#trace-debug-panel .trace-tabs {
    display: flex;
    align-items: center;
    gap: 4px;
}

#trace-debug-panel .trace-tab {
    padding: 8px 16px;
    font-size: 12px;
    font-weight: 600;
    color: #a0aec0;
    background: transparent;
    border: none;
    border-bottom: 2px solid transparent;
    cursor: pointer;
    transition: all 0.2s ease;
    text-transform: uppercase;
    letter-spacing: 0.5px;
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
    margin-left: 6px;
    background: rgba(102, 126, 234, 0.3);
    color: #667eea;
    border-radius: 9px;
    font-size: 10px;
    font-weight: 700;
}

/* ===== 内容区域 ===== */
#trace-debug-panel .trace-content {
    display: none;
    background: #0d1117;
    border-top: 1px solid #30363d;
    max-height: 400px;
    overflow-y: auto;
}

#trace-debug-panel .trace-content.active {
    display: block;
}

/* 折叠按钮收起整个内容区（不破坏 .active 语义，展开后仍只显示当前 tab） */
#trace-debug-panel.trace-panel-collapsed .trace-content {
    display: none !important;
}

#trace-debug-panel .trace-content-inner {
    padding: 20px;
}

/* ===== 数据列表 ===== */
#trace-debug-panel .trace-list {
    list-style: none;
}

#trace-debug-panel .trace-list-item {
    padding: 12px 0;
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
    align-items: center;
    gap: 12px;
    flex-wrap: nowrap;
    width: 100%;
    box-sizing: border-box;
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
}

/* ===== JSON Label/Value 通用样式（兼容动态渲染） ===== */
#trace-debug-panel .json-label {
    flex-shrink: 0;
    min-width: 200px;
    font-size: 12px;
    color: #8b949e;
    text-transform: uppercase;
    letter-spacing: 0.5px;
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
}

#trace-debug-panel .json-string-content {
    flex: 1;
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

/* ===== 折叠按钮 ===== */
#trace-debug-panel .trace-toggle {
    background: rgba(102, 126, 234, 0.2);
    border: 1px solid rgba(102, 126, 234, 0.3);
    color: #667eea;
    padding: 6px 12px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.2s ease;
    display: flex;
    align-items: center;
    gap: 6px;
}

#trace-debug-panel .trace-toggle:hover {
    background: rgba(102, 126, 234, 0.3);
}

#trace-debug-panel .trace-toggle svg {
    width: 14px;
    height: 14px;
    transition: transform 0.2s ease;
}

#trace-debug-panel .trace-toggle.collapsed svg {
    transform: rotate(-90deg);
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

/* ===== 响应式 ===== */
@media (max-width: 768px) {
    #trace-debug-panel .trace-toolbar {
        flex-wrap: wrap;
        height: auto;
        padding: 10px;
    }
    
    #trace-debug-panel .trace-tabs {
        order: 3;
        width: 100%;
        margin-top: 10px;
        overflow-x: auto;
    }
    
    #trace-debug-panel .trace-tab {
        white-space: nowrap;
    }
}
</style>

<div id="trace-debug-panel" style="display: none;">
    <!-- 工具栏 -->
    <div class="trace-toolbar">
        <div class="trace-toolbar-left">
            <div class="trace-logo">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                    <line x1="8" y1="21" x2="16" y2="21"></line>
                    <line x1="12" y1="17" x2="12" y2="21"></line>
                </svg>
                TRACE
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
        
        <div class="trace-tabs">
            @foreach($tabs ?? [] as $key => $label)
                <button class="trace-tab {{ $loop->first ? 'active' : '' }}" data-tab="{{ $key }}">
                    {{ $label }}
                    @if(isset($badges[$key]) && $badges[$key] > 0)
                        <span class="trace-tab-badge">{{ $badges[$key] }}</span>
                    @endif
                </button>
            @endforeach
        </div>
        
        <button class="trace-toggle" id="trace-panel-toggle" title="Toggle Panel">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="6 9 12 15 18 9"></polyline>
            </svg>
        </button>
    </div>
    
    <!-- 内容区域 -->
    @foreach($contents ?? [] as $key => $content)
        <div class="trace-content {{ $loop->first ? 'active' : '' }}" data-content="{{ $key }}">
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
    if (!panel) return;
    
    // 显示面板
    panel.style.display = 'block';
    
    // 标签切换
    const tabs = panel.querySelectorAll('.trace-tab');
    const contents = panel.querySelectorAll('.trace-content');
    
    tabs.forEach(tab => {
        tab.addEventListener('click', function() {
            const targetTab = this.dataset.tab;
            
            // 更新标签状态
            tabs.forEach(t => t.classList.remove('active'));
            this.classList.add('active');
            
            // 更新内容显示
            contents.forEach(c => {
                c.classList.toggle('active', c.dataset.content === targetTab);
            });
        });
    });
    
    // 折叠/展开（注意：不能直接改 .trace-content 的 inline display，
    // 否则展开后所有 tab 内容会同时显示，破坏 .trace-content.active 的语义；
    // 改为给面板容器加 collapsed class，由 CSS 统一控制内容区显隐。）
    const toggle = document.getElementById('trace-panel-toggle');
    let isExpanded = true;

    if (toggle) {
        toggle.addEventListener('click', function() {
            isExpanded = !isExpanded;
            this.classList.toggle('collapsed', !isExpanded);
            panel.classList.toggle('trace-panel-collapsed', !isExpanded);
        });
    }
    
    // JSON 展开/折叠实现（面板自包含：Blade 面板不加载 trace.js，必须内联定义）
    function toggleJson(arrowElement) {
        if (!arrowElement) return;
        var preElement = arrowElement.nextElementSibling;
        if (!preElement || !preElement.getAttribute) return;

        // 优先读取 initJsonDisplay 写入的 data-original；Blade 面板未执行该初始化时
        // 直接回退到 pre 的 textContent，确保手动点击仍可展开/收起。
        var originalJson = preElement.getAttribute('data-original');
        if (!originalJson) {
            originalJson = preElement.textContent ? preElement.textContent.trim() : '';
            if (originalJson) {
                preElement.setAttribute('data-original', originalJson);
            }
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
    // 兼容其他脚本/内联 onclick 通过全局访问
    window.toggleJson = toggleJson;

    // 注意：json-arrow 的展开/折叠由元素自身的内联 onclick="toggleJson(this)" 处理
    // （json-arrow 片段统一带该属性，heredoc 与 Blade 两种面板共用）。
    // 这里不再重复委托处理，否则同一次点击会执行两次 toggle（展开后立刻被收起），
    // 表现为“点击箭头无反应”。仅保留 SQL 分组切换的委托（SQL 分组 div 无内联 handler）。
    panel.addEventListener('click', function(e) {
        // SQL 分组切换
        var sqlHeader = e.target.closest('.sql-group-header');
        if (sqlHeader) {
            var sqlGroup = sqlHeader.closest('.sql-group');
            if (sqlGroup) {
                sqlGroup.classList.toggle('collapsed');
            }
        }
    });
    
    // 监听父页面命令（iframe 隔离模式下使用）
    window.addEventListener('message', function(e) {
        if (!e.data || typeof e.data._trc !== 'string') return;
        switch(e.data._trc) {
            case 'esc':
                // 父页面发送的 ESC 命令：收起面板内容
                if (panel) panel.style.display = 'none';
                break;
            case 'show':
                // 父页面发送的显示命令：恢复面板
                if (panel) panel.style.display = 'block';
                break;
        }
    });
    
    // 键盘快捷键（iframe 内聚焦时仍可响应）
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            if (panel && panel.style.display !== 'none') {
                // 通知父页面隐藏整个 iframe，父页面会显示重开按钮
                try { window.parent.postMessage({_trc:'esc'}, '*'); } catch(ex) {}
                panel.style.display = 'none';
            }
        }
        
        // Ctrl+Shift+D 重新打开面板
        if (e.ctrlKey && e.shiftKey && (e.key === 'D' || e.key === 'd')) {
            e.preventDefault();
            panel.style.display = 'block';
            try { window.parent.postMessage({_trh: Math.max(document.body.scrollHeight, 50)}, '*'); } catch(ex) {}
        }
    });
    
    // 复制 JSON 值功能
    // 注意：navigator.clipboard 仅在安全上下文（https / localhost）才存在；
    // 在 http 站点或沙箱 iframe 中为 undefined，直接访问 writeText 会抛 TypeError。
    panel.addEventListener('dblclick', function(e) {
        var jsonValue = e.target.closest('.json-string-content');
        if (!jsonValue) return;
        var text = jsonValue.textContent.trim();
        if (!text) return;

        function copyFeedback() {
            // 短暂视觉反馈
            jsonValue.style.backgroundColor = 'rgba(102, 126, 234, 0.2)';
            setTimeout(function() {
                jsonValue.style.backgroundColor = '';
            }, 300);
        }

        try {
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                navigator.clipboard.writeText(text).then(copyFeedback, function() {});
            } else {
                // 回退：临时 textarea + execCommand('copy')（http 等非安全上下文）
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
