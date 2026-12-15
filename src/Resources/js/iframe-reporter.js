(function() {
    'use strict';
    function reportHeight() {
        var h = Math.max(
            document.body.scrollHeight || 0,
            document.documentElement.scrollHeight || 0,
            document.body.offsetHeight || 0,
            document.documentElement.offsetHeight || 0
        );
        if (h < 1) h = 1;
        try { window.parent.postMessage({_trh:h}, '*'); } catch(e) {}
    }
    // 延迟多次报告，确保内容完全渲染
    setTimeout(reportHeight, 30);
    setTimeout(reportHeight, 150);
    setTimeout(reportHeight, 500);
    // 监听 DOM 变化自动上报
    var observer = new MutationObserver(function() { setTimeout(reportHeight, 30); });
    observer.observe(document.body, {
        childList: true, subtree: true, attributes: true,
        attributeFilter: ['class', 'style', 'hidden']
    });
    // 监听父页面命令
    window.addEventListener('message', function(e) {
        if (!e.data || typeof e.data._trc !== 'string') return;
        var d = document;
        var panel = d.getElementById('trace-debug-panel');
        var container = d.querySelector('#trace-tools-box .tabs-container');
        var logo = d.querySelector('#trace-tools-box .trace-logo');
        switch(e.data._trc) {
            case 'esc':
                // trace-debug-panel: 隐藏面板
                if (panel) { panel.style.display = 'none'; }
                // trace-tools-box: 收起 tabs，显示 logo
                if (container) { container.classList.remove('visible'); }
                if (logo) { logo.classList.remove('hidden'); }
                setTimeout(reportHeight, 200);
                break;
            case 'show':
                // trace-debug-panel: 显示面板
                if (panel) { panel.style.display = 'block'; }
                // trace-tools-box: 展开 tabs，隐藏 logo
                if (container) { container.classList.add('visible'); }
                if (logo) { logo.classList.add('hidden'); }
                setTimeout(reportHeight, 200);
                break;
        }
    });
})();
