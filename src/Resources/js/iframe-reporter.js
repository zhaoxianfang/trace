(function() {
    'use strict';

    // 默认不展开面板：iframe 保持 80x20 折叠态（仅显示右下角悬浮图标）。
    // 仅在面板展开时上报高度，供父页面按需调整（父页面固定 320px 高度，上报仅作兼容）。
    function isPanelOpen() {
        var panel = document.getElementById('trace-debug-panel');
        if (panel) {
            return !panel.classList.contains('trace-panel-hidden') && getComputedStyle(panel).display !== 'none';
        }
        var container = document.querySelector('#trace-tools-box .tabs-container');
        if (container) {
            return container.classList.contains('visible');
        }
        return false;
    }

    function reportHeight() {
        if (!isPanelOpen()) return;
        var h = document.documentElement.clientHeight || window.innerHeight || 320;
        try { window.parent.postMessage({_trh: h}, '*'); } catch(e) {}
    }

    // 监听 DOM 变化自动上报（仅展开时）
    var observer = new MutationObserver(function() {
        if (isPanelOpen()) setTimeout(reportHeight, 30);
    });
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
        var fab = d.getElementById('trace-panel-fab');
        switch (e.data._trc) {
            case 'esc':
            case 'collapsed':
                // trace-debug-panel: 收起面板，显示右下角悬浮图标
                if (panel) { panel.classList.add('trace-panel-hidden'); }
                if (fab) { fab.style.display = 'inline-flex'; }
                // trace-tools-box: 收起 tabs，显示 logo
                if (container) { container.classList.remove('visible'); }
                if (logo) { logo.classList.remove('hidden'); }
                break;
            case 'show':
            case 'expanded':
                // trace-debug-panel: 展开面板，隐藏右下角悬浮图标
                if (panel) { panel.classList.remove('trace-panel-hidden'); }
                if (fab) { fab.style.display = 'none'; }
                // trace-tools-box: 展开 tabs，隐藏 logo
                if (container) { container.classList.add('visible'); }
                if (logo) { logo.classList.add('hidden'); }
                setTimeout(reportHeight, 100);
                break;
        }
    });
})();
