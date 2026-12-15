{{-- Trace 数据项组件 --}}
@php
    $filePath = $data['file_path'] ?? '';
    $line = $data['line'] ?? 1;
    $local = $data['local'] ?? '';
    $basePath = $data['base_path'] ?? $filePath;
    $var = $data['var'] ?? null;
    $editor = $data['editor'] ?? 'phpstorm';
    $editor = is_string($editor) && preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*$/', $editor) ? $editor : 'phpstorm';
    $rightType = $data['right'] ?? '';
@endphp

<span class="json-label">{{ $local }}</span>
<span class="json-string-content" style="font-size:13px;">
    <a href="{{ $editor }}://open?file={{ rawurlencode((string) $filePath) }}&amp;line={{ (int) $line }}" class="phpdebugbar-link">
        {{ $basePath }}#{{ $line }}
    </a>
</span>

@if(is_array($var) && !empty($var))
    <span class="json-arrow-pre-wrapper json-arrow-pre-wrapper-inline">
        <span class="json-arrow" onclick="toggleJson(this)">▶</span>
        <pre class="json">{{ json_encode($var, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) }}</pre>
    </span>
@elseif(is_array($var))
    <span class='json-string-content'>[]</span>
@else
    <span class='json-string-content'>
        @if(is_scalar($var) || is_null($var))
            {{ format_param($var) }}
        @elseif(is_object($var) && method_exists($var, '__toString'))
            {{ (string) $var }}
        @else
            {{ get_debug_type($var) }}
        @endif
    </span>
@endif

@if($rightType)
    <span class="json-right">{{ $rightType }}</span>
@endif
