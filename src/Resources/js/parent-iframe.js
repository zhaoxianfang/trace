(function() {
    'use strict';
    var iframe = document.getElementById('__IFRAME_ID__');
    if (!iframe) return;

    // 展开态尺寸常量（窄屏自适应：100vw 但不超过可视宽度）
    var EXPANDED_HEIGHT = 320; // px，固定高度，内容区自行滚动
    var COLLAPSED_WIDTH = '80px';
    var COLLAPSED_HEIGHT = 20;

    // 冷却期状态：折叠后短时间内 _trh 消息不可靠（iframe 视口还在收缩），
    // 阻止 _trh 误触 re-expand，并在冷却结束后根据最后收到的 _trh 值决定是否需要展开
    var collapseCooldown = false;
    var cooldownTimer = null;
    var pendingTrh = null; // 冷却期内最后收到的 _trh 高度值

    // 当前是否处于展开态（默认折叠：右下角悬浮图标）
    var isExpanded = false;

    // 设置 iframe 为展开态（全宽面板，固定 320px 高度）
    function setExpanded() {
        isExpanded = true;
        iframe.style.left = '0';
        iframe.style.right = 'auto';
        iframe.style.width = '100vw';
        iframe.style.maxWidth = '100vw';
        iframe.style.height = EXPANDED_HEIGHT + 'px';
        iframe.style.pointerEvents = 'auto';
        iframe.style.display = 'block';
        hideReopenBtn();
    }

    // 设置 iframe 为折叠态（右下角悬浮图标），完整恢复初始样式
    function setCollapsed() {
        isExpanded = false;
        iframe.style.left = 'auto';
        iframe.style.right = '0';
        iframe.style.width = COLLAPSED_WIDTH;
        iframe.style.maxWidth = '100vw';
        iframe.style.height = COLLAPSED_HEIGHT + 'px';
        iframe.style.pointerEvents = 'auto';
        // 将 display 重置为空字符串，让 CSS 中 display: block !important 生效
        iframe.style.display = '';
        hideReopenBtn();
    }

    // 启动折叠冷却期
    function startCollapseCooldown() {
        collapseCooldown = true;
        pendingTrh = null;
        if (cooldownTimer) clearTimeout(cooldownTimer);
        cooldownTimer = setTimeout(function() {
            collapseCooldown = false;
            cooldownTimer = null;
            pendingTrh = null;
        }, 400);
    }

    // 接收 iframe 消息（高度上报 + 命令）
    window.addEventListener('message', function(e) {
        if (!e.data) return;

        // iframe 内展开命令（悬浮图标点击 / Ctrl+Shift+D）→ 展开
        if (e.data._trc === 'expanded') {
            setExpanded();
            return;
        }
        // iframe 内折叠命令（关闭按钮 / ESC）→ 折叠到右下角悬浮图标
        if (e.data._trc === 'collapsed') {
            setCollapsed();
            startCollapseCooldown();
            return;
        }
        // 兼容旧消息：iframe 内的 ESC 命令 → 折叠到右下角悬浮图标（不再隐藏 iframe，用户可通过图标重开）
        if (e.data._trc === 'esc') {
            setCollapsed();
            startCollapseCooldown();
            return;
        }

        // 高度上报：仅用于兼容旧的折叠/展开切换（默认折叠，不主动展开）
        if (typeof e.data._trh === 'number') {
            if (!iframe || !document.body.contains(iframe)) return;
            // 默认折叠态：忽略高度上报，只有用户主动点击悬浮图标才展开
            return;
        }
    });

    // 全局键盘快捷键
    function handleKeydown(e) {
        if (!iframe || !document.body.contains(iframe)) {
            document.removeEventListener('keydown', handleKeydown);
            return;
        }
        // ESC: 折叠回右下角悬浮图标
        if (e.key === 'Escape') {
            if (isExpanded) {
                setCollapsed();
                startCollapseCooldown();
                try { iframe.contentWindow.postMessage({_trc:'collapsed'}, '*'); } catch(ex) {}
            }
        }
        // Ctrl+Shift+D: 展开面板
        if (e.ctrlKey && e.shiftKey && (e.key === 'D' || e.key === 'd')) {
            e.preventDefault();
            iframe.style.display = 'block';
            setExpanded();
            hideReopenBtn();
            try { iframe.contentWindow.postMessage({_trc:'expanded'}, '*'); } catch(ex) {}
        }
    }
    document.addEventListener('keydown', handleKeydown);

    // 浮动重开按钮（保留兼容：某些宿主页面/旧消息仍可能触发）
    var reopenBtn = null;
    function showReopenBtn() {
        if (reopenBtn) return;
        reopenBtn = document.createElement('div');
        reopenBtn.id = 'trace-reopen-btn';
        reopenBtn.innerHTML = '&#x1F4CA;';
        reopenBtn.title = '打开 Trace 调试面板 (Ctrl+Shift+D)';
        var s = reopenBtn.style;
        s.position = 'fixed';
        s.bottom = '10px';
        s.right = '10px';
        s.zIndex = '2147483647';
        s.width = '40px';
        s.height = '40px';
        s.borderRadius = '20px';
        s.background = 'linear-gradient(135deg, #667eea, #764ba2)';
        s.color = '#fff';
        s.fontSize = '20px';
        s.display = 'flex';
        s.alignItems = 'center';
        s.justifyContent = 'center';
        s.cursor = 'pointer';
        s.boxShadow = '0 4px 15px rgba(102,126,234,.3)';
        s.border = 'none';
        s.userSelect = 'none';
        s.transition = 'transform .2s';
        reopenBtn.addEventListener('click', function() {
            iframe.style.display = 'block';
            setExpanded();
            hideReopenBtn();
            try { iframe.contentWindow.postMessage({_trc:'expanded'}, '*'); } catch(ex) {}
        });
        reopenBtn.addEventListener('mouseenter', function() { this.style.transform = 'scale(1.1)'; });
        reopenBtn.addEventListener('mouseleave', function() { this.style.transform = 'scale(1)'; });
        document.body.appendChild(reopenBtn);
    }
    function hideReopenBtn() {
        if (reopenBtn) { reopenBtn.remove(); reopenBtn = null; }
    }
})();
