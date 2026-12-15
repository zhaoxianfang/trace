(function() {
    'use strict';
    var iframe = document.getElementById('__IFRAME_ID__');
    if (!iframe) return;

    // 展开态尺寸常量
    var EXPANDED_WIDTH = '100vw';
    var EXPANDED_HEIGHT = 320; // px，固定高度，内容区自行滚动
    var COLLAPSED_WIDTH = '80px';
    var COLLAPSED_HEIGHT = 20;

    // 冷却期状态：折叠后短时间内 _trh 消息不可靠（iframe 视口还在收缩），
    // 阻止 _trh 误触 re-expand，并在冷却结束后根据最后收到的 _trh 值决定是否需要展开
    var collapseCooldown = false;
    var cooldownTimer = null;
    var pendingTrh = null; // 冷却期内最后收到的 _trh 高度值

    // 设置 iframe 为展开态（全宽面板，固定 320px 高度）
    function setExpanded() {
        iframe.style.left = '0';
        iframe.style.right = 'auto';
        iframe.style.width = EXPANDED_WIDTH;
        iframe.style.height = EXPANDED_HEIGHT + 'px';
        iframe.style.pointerEvents = 'auto';
        iframe.style.display = 'block';
    }

    // 设置 iframe 为折叠态（右下角 logo），完整恢复初始样式
    function setCollapsed() {
        iframe.style.left = 'auto';
        iframe.style.right = '0';
        iframe.style.width = COLLAPSED_WIDTH;
        iframe.style.height = COLLAPSED_HEIGHT + 'px';
        iframe.style.pointerEvents = 'auto';
        // 将 display 重置为空字符串，让 CSS 中 display: block !important 生效，
        // 避免 Ctrl+Shift+D 等历史操作遗留的 inline display 值干扰布局
        iframe.style.display = '';
    }

    // 启动折叠冷却期
    function startCollapseCooldown() {
        collapseCooldown = true;
        pendingTrh = null;
        if (cooldownTimer) clearTimeout(cooldownTimer);
        cooldownTimer = setTimeout(function() {
            collapseCooldown = false;
            cooldownTimer = null;
            // 冷却结束：若期间收到展开高度请求（h > 50），则执行展开
            if (pendingTrh !== null && pendingTrh > 50) {
                setExpanded();
            }
            pendingTrh = null;
        }, 400);
    }

    // 接收 iframe 消息（高度上报 + 命令）
    window.addEventListener('message', function(e) {
        if (!e.data) return;
        // 高度上报：仅用于判断折叠/展开状态切换，不动态调整尺寸
        if (typeof e.data._trh === 'number') {
            if (!iframe || !document.body.contains(iframe)) return;
            var h = Math.max(e.data._trh, 1);
            if (collapseCooldown) {
                // 冷却期内只记录最新高度，不执行任何尺寸操作
                pendingTrh = h;
                return;
            }
            if (iframe.style.display !== 'none') {
                if (h > 50) {
                    setExpanded();
                } else {
                    setCollapsed();
                }
            }
        }
        // iframe 内的 ESC 命令 → 隐藏 iframe
        if (e.data._trc === 'esc' && iframe.style.display !== 'none') {
            iframe.style.display = 'none';
            iframe.style.height = '0px';
            iframe.style.pointerEvents = 'none';
            showReopenBtn();
        }
        // iframe 内的折叠命令（trace-tools-box 关闭按钮/ESC）→ 折叠 iframe 到右下角
        if (e.data._trc === 'collapsed' && iframe.style.display !== 'none') {
            setCollapsed();
            startCollapseCooldown();
        }
    });

    // 全局键盘快捷键
    function handleKeydown(e) {
        if (!iframe || !document.body.contains(iframe)) {
            document.removeEventListener('keydown', handleKeydown);
            return;
        }
        // ESC: 隐藏面板
        if (e.key === 'Escape') {
            if (iframe.style.display !== 'none') {
                iframe.style.display = 'none';
                iframe.style.height = '0px';
                iframe.style.pointerEvents = 'none';
                showReopenBtn();
                try { iframe.contentWindow.postMessage({_trc:'esc'}, '*'); } catch(ex) {}
            }
        }
        // Ctrl+Shift+D: 重新打开（展开态）
        if (e.ctrlKey && e.shiftKey && (e.key === 'D' || e.key === 'd')) {
            e.preventDefault();
            iframe.style.display = 'block';
            setExpanded();
            hideReopenBtn();
            try { iframe.contentWindow.postMessage({_trc:'show'}, '*'); } catch(ex) {}
        }
    }
    document.addEventListener('keydown', handleKeydown);

    // 浮动重开按钮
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
            try { iframe.contentWindow.postMessage({_trc:'show'}, '*'); } catch(ex) {}
        });
        reopenBtn.addEventListener('mouseenter', function() { this.style.transform = 'scale(1.1)'; });
        reopenBtn.addEventListener('mouseleave', function() { this.style.transform = 'scale(1)'; });
        document.body.appendChild(reopenBtn);
    }
    function hideReopenBtn() {
        if (reopenBtn) { reopenBtn.remove(); reopenBtn = null; }
    }
})();
