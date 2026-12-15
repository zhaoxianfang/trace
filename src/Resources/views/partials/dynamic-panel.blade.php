<div id="trace-tools-box">
    <div class="trace-logo">
        <img src="data:image/png;base64,{{ $logoBase64 }}" alt="Logo" style="height: 18px;" class="logo">
        <span class="title">Trace</span>
    </div>
    <div class="tabs-container">
        <div class="tabs-header">
            <img src="data:image/png;base64,{{ $logoBase64 }}" alt="Logo" class="tabs-logo-small">
            <div class="tabs-menu">{{{ $tabHeaders }}}</div>
            <div class="tabs-close" title="关闭调试面板 (ESC)">×</div>
        </div>
        {{{ $tabContents }}}
    </div>
</div>
