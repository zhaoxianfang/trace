// ========================================
// Trace 调试工具 JavaScript
// ========================================

// 防止重复初始化
if (!window.__traceInitialized) {
    window.__traceInitialized = true;

    const CONFIG = {
        clickDebounceTime: 300,
        textMaxLength: 100,
    };

    let isClickAllowed = true;

    function trace_reset_allowed_value() {
        isClickAllowed = false;
        setTimeout(function() { isClickAllowed = true; }, CONFIG.clickDebounceTime);
    }

    /** 安全获取元素 */
    function $t(selector, parent) {
        parent = parent || document;
        try { return parent.querySelector(selector); } catch (e) { return null; }
    }

    /** 安全获取元素列表 */
    function $$t(selector, parent) {
        parent = parent || document;
        try { return Array.from(parent.querySelectorAll(selector)); } catch (e) { return []; }
    }

    function initTrace() {
        initTabSwitch();
        initJsonDisplay();
        initTextExpansion();
        initClickHandlers();
        initKeyboardShortcuts();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initTrace);
    } else {
        initTrace();
    }

    /** Tab 切换（含窄屏下 tabs 水平滚动：滚轮转横向、鼠标拖拽、左右按钮、溢出渐隐、切换后滚入视口、键盘左右切换） */
    function initTabSwitch() {
        var tabItems = $$t("#trace-tools-box .tabs-item");
        var tabContents = $$t("#trace-tools-box .tabs-content");
        if (!tabItems.length || !tabContents.length) return;

        var tabsMenu = $t("#trace-tools-box .tabs-menu");
        var tabsWrap = $t("#trace-tools-box .tabs-menu-wrap");
        var tabsPrev = $t("#trace-tools-box .tabs-nav-prev");
        var tabsNext = $t("#trace-tools-box .tabs-nav-next");

        function updateOverflow() {
            if (!tabsMenu) return;
            var overflow = tabsMenu.scrollWidth > tabsMenu.clientWidth + 1;
            tabsMenu.classList.toggle('is-overflowing', overflow);
            if (tabsWrap) tabsWrap.classList.toggle('is-overflowing', overflow);
            if (overflow) {
                var atStart = tabsMenu.scrollLeft <= 1;
                var atEnd = tabsMenu.scrollLeft + tabsMenu.clientWidth >= tabsMenu.scrollWidth - 1;
                tabsMenu.classList.toggle('at-start', atStart);
                tabsMenu.classList.toggle('at-end', atEnd);
                if (tabsPrev) tabsPrev.classList.toggle('is-disabled', atStart);
                if (tabsNext) tabsNext.classList.toggle('is-disabled', atEnd);
            } else {
                tabsMenu.classList.remove('at-start', 'at-end');
                if (tabsPrev) tabsPrev.classList.remove('is-disabled');
                if (tabsNext) tabsNext.classList.remove('is-disabled');
            }
        }

        function ensureVisible(item) {
            if (!tabsMenu || !item) return;
            var barRect = tabsMenu.getBoundingClientRect();
            var itemRect = item.getBoundingClientRect();
            if (itemRect.left < barRect.left) {
                tabsMenu.scrollLeft -= (barRect.left - itemRect.left) + 8;
            } else if (itemRect.right > barRect.right) {
                tabsMenu.scrollLeft += (itemRect.right - barRect.right) + 8;
            }
        }

        function scrollTabsBy(direction) {
            if (!tabsMenu) return;
            var step = Math.max(120, Math.round(tabsMenu.clientWidth * 0.75));
            tabsMenu.scrollLeft += direction * step;
        }

        var suppressClick = false;

        function activateTab(index) {
            tabItems.forEach(function(item, i) {
                if (item && tabContents[i]) {
                    item.classList.toggle("active", i === index);
                    item.setAttribute('aria-selected', i === index ? 'true' : 'false');
                    item.setAttribute('tabindex', i === index ? '0' : '-1');
                    tabContents[i].classList.toggle("active", i === index);
                }
            });
            ensureVisible(tabItems[index]);
        }

        tabItems.forEach(function(tab, index) {
            if (tab) {
                tab.addEventListener("click", function(e) {
                    e.stopPropagation();
                    if (suppressClick) return; // 拖拽横向滚动结束后不触发 tab 切换
                    activateTab(index);
                });
            }
        });

        if (tabsMenu) {
            tabsMenu.addEventListener('scroll', updateOverflow, { passive: true });

            tabsMenu.addEventListener('wheel', function(e) {
                if (tabsMenu.scrollWidth <= tabsMenu.clientWidth + 1) return;
                var delta = Math.abs(e.deltaX) > Math.abs(e.deltaY) ? e.deltaX : e.deltaY;
                if (delta === 0) return;
                tabsMenu.scrollLeft += delta;
                e.preventDefault();
            }, { passive: false });

            // 鼠标按住拖动横向滚动（mousedown 不能 preventDefault，否则 drag 机制会把 click 派发给容器）
            var dragState = null;
            tabsMenu.addEventListener('mousedown', function(e) {
                if (tabsMenu.scrollWidth <= tabsMenu.clientWidth + 1) return;
                if (e.button !== 0 && e.button !== 1) return;
                dragState = { startX: e.clientX, startLeft: tabsMenu.scrollLeft, moved: false, button: e.button };
                if (e.button === 0) tabsMenu.classList.add('is-dragging');
            });
            document.addEventListener('mousemove', function(e) {
                if (!dragState) return;
                var dx = e.clientX - dragState.startX;
                if (Math.abs(dx) > 3) dragState.moved = true;
                if (dragState.moved) {
                    tabsMenu.scrollLeft = dragState.startLeft - dx;
                    if (dragState.button === 0) e.preventDefault();
                }
            });
            document.addEventListener('mouseup', function() {
                if (!dragState) return;
                var wasDrag = dragState.moved;
                if (dragState.button === 0) tabsMenu.classList.remove('is-dragging');
                dragState = null;
                if (wasDrag) {
                    suppressClick = true;
                    setTimeout(function() { suppressClick = false; }, 0);
                }
            });

            tabsMenu.addEventListener('keydown', function(e) {
                if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
                var idx = tabItems.indexOf(document.activeElement);
                if (idx < 0) return;
                var next = tabItems[e.key === 'ArrowRight' ? Math.min(idx + 1, tabItems.length - 1) : Math.max(idx - 1, 0)];
                if (!next) return;
                e.preventDefault();
                next.focus();
                next.click();
            });
        }

        if (tabsPrev) tabsPrev.addEventListener('click', function(e) { e.stopPropagation(); scrollTabsBy(-1); });
        if (tabsNext) tabsNext.addEventListener('click', function(e) { e.stopPropagation(); scrollTabsBy(1); });

        window.addEventListener('resize', function() {
            updateOverflow();
            ensureVisible($t("#trace-tools-box .tabs-item.active"));
        });

        activateTab(0);
        updateOverflow();
    }

    /** JSON 显示初始化 */
    function initJsonDisplay() {
        var jsonElements = $$t("#trace-tools-box .json");
        var arrowElements = $$t("#trace-tools-box .json-arrow");

        if (!jsonElements.length) return;

        jsonElements.forEach(function(jsonElement, index) {
            if (!jsonElement) return;
            try {
                var jsonText = extractJson(jsonElement.textContent ? jsonElement.textContent.trim() : '');
                jsonElement.setAttribute("data-original", jsonText || '[]');

                if (arrowElements[index] && jsonText) {
                    var jsonData;
                    try { jsonData = JSON.parse(jsonText); } catch (e) { jsonData = { error: 'Invalid JSON' }; }
                    var len = Array.isArray(jsonData) ? jsonData.length : Object.keys(jsonData).length;
                    var prefix = Array.isArray(jsonData) ? 'array' : 'object';
                    jsonElement.textContent = JSON.stringify(jsonData, null, 4);
                    arrowElements[index].textContent = '\u25B6 ' + prefix + ':' + len;
                }
            } catch (e) { /* ignore */ }
        });
    }

    /** 文本展开/收起 */
    function initTextExpansion() {
        $$t('#trace-tools-box .json-label').forEach(function(label) {
            if (!label || label.closest('.sql-group-content') || label.querySelector('.expand-btn')) return;

            var text = label.textContent;
            if (!text || text.length <= CONFIG.textMaxLength) return;

            var full = text;
            var short = text.substring(0, CONFIG.textMaxLength) + '...';

            var wrapper = document.createElement('span');
            wrapper.className = 'expand-btn-wrapper';
            var btn = document.createElement('span');
            btn.className = 'expand-btn';
            btn.textContent = '\u5c55\u5f00';
            wrapper.appendChild(btn);

            label.textContent = short;
            label.appendChild(wrapper);
            label.classList.add('truncated');

            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                e.preventDefault();
                var expanded = label.classList.toggle('expanded');
                btn.textContent = expanded ? '\u6536\u8d77' : '\u5c55\u5f00';
                label.textContent = expanded ? full : short;
                label.appendChild(wrapper);
                expanded ? label.classList.remove('truncated') : label.classList.add('truncated');
            });
        });

        initSqlGroups();
    }

    /** SQL分组展开/收起 */
    function initSqlGroups() {
        $$t('#trace-tools-box .sql-group-header').forEach(function(header) {
            if (!header) return;
            header.addEventListener('click', function(e) {
                e.stopPropagation();
                e.preventDefault();
                var group = header.parentElement;
                if (group && group.classList.contains('sql-group')) {
                    group.classList.toggle('collapsed');
                }
            });
        });
    }

    /** 点击事件 */
    function initClickHandlers() {
        document.addEventListener('click', function(e) {
            var tabsLogoEvent = e.target.closest("#trace-tools-box .trace-logo");
            var closeButton = e.target.closest("#trace-tools-box .tabs-close");
            var tabsContainerDom = $t("#trace-tools-box .tabs-container");
            var tabsLogoDom = $t("#trace-tools-box .trace-logo");

            if (!tabsContainerDom || !tabsLogoDom) return;

            if (tabsLogoEvent && isClickAllowed) {
                tabsLogoDom.classList.add('hidden');
                tabsContainerDom.classList.add('visible');
                trace_reset_allowed_value();
                // 通知父页面展开 iframe（全宽 + 320px）
                try { window.parent.postMessage({_trc:'expanded'}, '*'); } catch(ex) {}
            }

            if (closeButton && isClickAllowed) {
                tabsContainerDom.classList.remove('visible');
                tabsLogoDom.classList.remove('hidden');
                trace_reset_allowed_value();
                // 立即通知父页面折叠 iframe（不依赖 MutationObserver 高度上报）
                try { window.parent.postMessage({_trc:'collapsed'}, '*'); } catch(ex) {}
            }
        });
    }

    /** 键盘快捷键 */
    function initKeyboardShortcuts() {
        document.addEventListener('keydown', function(e) {
            if (e.key !== 'Escape') return;
            var tabsContainerDom = $t("#trace-tools-box .tabs-container");
            var tabsLogoDom = $t("#trace-tools-box .trace-logo");
            if (tabsContainerDom && tabsLogoDom && tabsContainerDom.classList.contains('visible')) {
                tabsContainerDom.classList.remove('visible');
                tabsLogoDom.classList.remove('hidden');
                // 立即通知父页面折叠 iframe
                try { window.parent.postMessage({_trc:'collapsed'}, '*'); } catch(ex) {}
            }
        });
    }

    /** 提取最外层的 {} 或 [] */
    function extractJson(text) {
        if (!text || typeof text !== 'string') return null;
        text = text.trim();
        if (!text.length) return null;

        var stack = [], start = -1;
        for (var i = 0; i < text.length; i++) {
            var ch = text[i];
            if (ch === '{' || ch === '[') {
                if (!stack.length) start = i;
                stack.push(ch);
            } else if (ch === '}' || ch === ']') {
                if (!stack.length) continue;
                var open = stack.pop();
                if ((open === '{' && ch !== '}') || (open === '[' && ch !== ']')) return null;
                if (!stack.length) return text.slice(start, i + 1);
            }
        }
        return null;
    }

    /** 展开/收起 JSON */
    function toggleJson(arrowElement) {
        if (!arrowElement) return;
        var preElement = arrowElement.nextElementSibling;
        if (!preElement || !preElement.getAttribute) return;

        var originalJson = preElement.getAttribute("data-original");
        if (!originalJson) return;

        var jsonData;
        try { jsonData = JSON.parse(originalJson); } catch (e) { jsonData = {}; }
        var len = Array.isArray(jsonData) ? jsonData.length : Object.keys(jsonData).length;
        var prefix = Array.isArray(jsonData) ? 'array' : 'object';

        if (preElement.classList.contains("show")) {
            arrowElement.textContent = '\u25B6 ' + prefix + ':' + len;
            preElement.classList.remove("show");
        } else {
            arrowElement.textContent = '\u25BC ' + prefix + ':' + len;
            preElement.classList.add("show");
        }
    }

    window.toggleJson = toggleJson;
}
