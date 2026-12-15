<div class="sql-group {{ $groupClass }} {{ $collapsed }}">
    <div class="sql-group-header">
        <div class="sql-group-title">
            <span>{{ $groupName }}</span>
            <span class="sql-group-count">{{ $sqlCount }}条</span>
        </div>
        <span class="sql-group-toggle">▼</span>
    </div>
    <ul class="sql-group-content">{{{ $sqlItems }}}</ul>
</div>
