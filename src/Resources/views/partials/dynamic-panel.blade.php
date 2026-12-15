<div id="trace-tools-box">
    <div class="trace-logo">
        <img src="data:image/png;base64,{{ $logoBase64 }}" alt="Logo" style="height: 18px;" class="logo">
        <span class="title">Trace</span>
    </div>
    <div class="tabs-container">
        <div class="tabs-header">
            <img src="data:image/png;base64,{{ $logoBase64 }}" alt="Logo" class="tabs-logo-small">
            <div class="tabs-menu-wrap">
                <button type="button" class="tabs-nav tabs-nav-prev" title="向左滚动 Tab" aria-label="向左滚动 Tab">&#8249;</button>
                <div class="tabs-menu">{{{ $tabHeaders }}}</div>
                <button type="button" class="tabs-nav tabs-nav-next" title="向右滚动 Tab" aria-label="向右滚动 Tab">&#8250;</button>
            </div>
            <div class="tabs-close" title="关闭调试面板 (ESC)">×</div>
        </div>
        {{{ $tabContents }}}
    </div>
</div>
