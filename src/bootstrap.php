<?php
/**
 * Trace 早期引导文件 - v6
 *
 * 零外部依赖，全部逻辑内联。保证在 Laravel 之前注册所有处理器。
 * 支持 CLI 纯文本、HTTP HTML、Ajax JSON 三种输出模式。
 */

$_trace_id = uniqid('tr_', true);
$_trace_ob_floor = ob_get_level();
$_trace_last = null;
$_trace_crit = false;
$_trace_child = false;

/* ── 立即抑制 PHP 默认错误显示 ── */
// Trace 包会全面接管错误显示；关闭 PHP 默认输出可防止 deprecated/notice
// 等错误与 Trace 渲染页面重叠污染。保留 error_log 记录供排查。
// 注意：CLI/artisan/PHPUnit 下不得关闭 display_errors，否则测试断言与命令行报错被吞，
// 仅 Web 环境才抑制（与下方"CLI 不接管 error/exception handler"保持一致）。
if (PHP_SAPI !== 'cli') {
  @ini_set('display_errors', '0');
}

/* ── 工具函数 ── */
function _t_clean(): void {
  $floor = $GLOBALS['_trace_ob_floor'] ?? 0;
  $l = ob_get_level();
  $i = 0;
  while ($l > $floor && $i < 20) { @ob_end_clean(); $nl = ob_get_level(); if ($nl === $l) break; $l = $nl; $i++; }
}
function _t_bytes(int $b): string {
  if($b<=0)return'0B';
  $u=['B','KB','MB','GB','TB'];$i=min((int)floor(log($b,1024)),4);
  return round($b/(1024**$i),2).' '.$u[$i];
}
function _t_mem(): string {
  try{$u=memory_get_usage(true);$l=ini_get('memory_limit');
  if($l==='-1'||$l==='')return _t_bytes($u).'/无限制';
  $l=trim(strtoupper($l));$v=(int)$l;$c=substr($l,-1);
  $lb=match($c){'G'=>$v*1073741824,'M'=>$v*1048576,'K'=>$v*1024,default=>$v>0?$v:0};
  return $lb>0?_t_bytes($u).'/'. _t_bytes($lb).' ('.round($u/$lb*100,1).'%)':_t_bytes($u).'/无限制';
  }catch(\Throwable){return '?';}
}
function _t_dbg(): bool {
  $d=$_ENV['APP_DEBUG']??$_SERVER['APP_DEBUG']??getenv('APP_DEBUG')??false;
  return is_string($d)?in_array(strtolower($d),['true','1','yes','on'],true):(bool)$d;
}
function _t_fatal(int $t): bool {
  $fatal = [E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR];
  if (defined('E_STRICT')) { $fatal[] = E_STRICT; }
  return in_array($t, $fatal, true);
}
function _t_names(int $n): string {
  static $m = null;
  if ($m === null) {
    $m = [E_ERROR=>'FATAL',E_WARNING=>'WARN',E_PARSE=>'PARSE',E_NOTICE=>'NOTICE',
      E_CORE_ERROR=>'CORE_ERR',E_CORE_WARNING=>'CORE_WARN',E_COMPILE_ERROR=>'COMPILE_ERR',
      E_COMPILE_WARNING=>'COMPILE_WARN',E_USER_ERROR=>'USER_ERR',E_USER_WARNING=>'USER_WARN',
      E_USER_NOTICE=>'USER_NOTICE',E_RECOVERABLE_ERROR=>'RECOVERABLE',E_DEPRECATED=>'DEPRECATED',
      E_USER_DEPRECATED=>'USER_DEP'];
    if (defined('E_STRICT')) { $m[E_STRICT] = 'STRICT'; }
  }
  return $m[$n] ?? 'UNKNOWN';
}
function _t_crit(string $m): bool {
  static $p=null;
  if($p===null)$p=['curl_multi_add_handle','curl_multi_','curl_share_',
    'unable to create socket','couldn\'t create socket','too many open','too many files',
    'resource temporarily unavailable','failed to open stream: too many','failed to create',
    'pcntl_fork','apcu_add','apc_add','opcache','mmap failed',
    'socket_create','socket_bind','socket_listen','socket_connect',
    'disk quota exceeded','no space left','connection pool exhausted','connection refused',
    'maximum number of','limit reached','exhausted','cache full','cache was full'];
  $l = function_exists('mb_strtolower') ? mb_strtolower($m) : strtolower($m);
  foreach($p as $v){if(str_contains($l,$v))return true;}
  return false;
}
function _t_is_ajax(): bool {
  return (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])==='xmlhttprequest')
      || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'],'application/json'));
}

/* ═══ 应急渲染（零依赖）═══ */
function _t_render(int $code, string $badge, string $msg, string $sug='', string $file='', int $line=0): void {
  global $_trace_id;

  // 规范化 HTTP 状态码，避免越界值（如业务码 1001 / 0 / 负数）被当作
  // HTTP 状态发出，造成「响应错误码与实际不符」或代理解析异常。
  if ($code < 100 || $code > 599) {
    $code = 500;
  }

  // ★ 关键：临时完全关闭 PHP 错误显示与报告，确保渲染过程不受任何 PHP 错误污染
  $prevDisplayErrors = ini_get('display_errors');
  $prevErrorReporting = error_reporting();
  @ini_set('display_errors', '0');
  error_reporting(0);

  try {
    _t_render_body($code, $badge, $msg, $sug, $file, $line, $prevErrorReporting);
  } finally {
    @ini_set('display_errors', $prevDisplayErrors === false ? '0' : $prevDisplayErrors);
    error_reporting($prevErrorReporting);
  }
}

/**
 * 应急渲染主体（分离出来以便恢复错误显示设置）
 */
function _t_render_body(int $code, string $badge, string $msg, string $sug = '', string $file = '', int $line = 0, int $prevErrorReporting = 0): void {
  global $_trace_id;

  _t_clean();

  // ★ CLI 模式：纯文本 + ANSI 颜色（优化版）
  if (PHP_SAPI === 'cli') {
    $isD = _t_dbg();
    $mem = ''; $peak = '';
    try {
      $u = memory_get_usage(true);
      $p = memory_get_peak_usage(true);
      $mem = _t_bytes($u);
      $peak = _t_bytes($p);
    } catch (\Throwable) {}

    $out = [];
    $out[] = '';
    $out[] = "  \033[48;5;196m\033[1;97m  ⚠ TRACE ERROR  \033[0m";
    $out[] = '';
    $out[] = "  \033[1;91m▸ Status:\033[0m  {$code}";
    $out[] = "  \033[1;91m▸ Type:\033[0m    {$badge}";
    $out[] = "  \033[1;91m▸ Message:\033[0m {$msg}";
    if (!empty($sug)) {
      $out[] = '';
      $out[] = "  \033[1;96m▸ Suggestion:\033[0m";
      foreach (explode("\n", $sug) as $sgLine) {
        $sgLine = trim($sgLine);
        if ($sgLine !== '') $out[] = "      • {$sgLine}";
      }
    }
    if ($isD && !empty($file)) {
      $out[] = '';
      $out[] = "  \033[0;90m▸ File:\033[0m {$file}:{$line}";
    }
    $out[] = '';
    $out[] = "  \033[0;90m  PHP:    \033[0m" . PHP_VERSION;
    if ($mem !== '') $out[] = "  \033[0;90m  Memory: \033[0m{$mem} (peak: {$peak})";
    $out[] = "  \033[0;90m  ID:     \033[0m{$_trace_id}";
    $out[] = "  \033[0;90m  Time:   \033[0m" . date('Y-m-d H:i:s');
    $out[] = '';
    $out[] = "  \033[0;90m" . str_repeat('─', 50) . "\033[0m";
    $out[] = '';

    echo implode("\n", $out);
    return;
  }

  // ★ Ajax 模式：JSON（优化版，统一响应结构）
  if (_t_is_ajax()) {
    if (!headers_sent()) {
      http_response_code($code);
      header('Content-Type: application/json; charset=utf-8');
    }
    $resp = [
      'success' => false,
      'code'    => $code,
      'message' => $msg,
      'meta'    => [
        'request_id' => $_trace_id,
        'timestamp'  => date('c'),
        'php'        => PHP_VERSION,
      ],
    ];
    if (_t_dbg()) {
      $resp['debug'] = [
        'type'       => $badge,
        'file'       => $file,
        'line'       => $line,
        'suggestion' => $sug,
      ];
    }
    echo json_encode($resp, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return;
  }

  // ★ HTTP 模式：HTML（深蓝科技风，与 yoc resources/views/errors/error.html 同风格）
  if(!headers_sent()){http_response_code($code);header('Content-Type:text/html;charset=utf-8');}

  // 模板文件位于 src/Resources/views/errors/fallback.html，优先委托 ErrorPageRenderer/TemplateRenderer；
  // 类未加载（Composer autoload 尚未介入的极端场景）时由 ErrorPageRenderer 内部读模板，仍不可读才落到下方极简兜底。
  // 首页链接：优先 trace.home_url 配置（单个配置入口），未配置时再回退环境变量 TRACE_HOME_URL
  $homeUrl = '/';
  if (class_exists('\\zxf\\Trace\\Helpers\\EnvHelper')) {
    $homeUrl = \zxf\Trace\Helpers\EnvHelper::homeUrl();
  } else {
    $configuredHome = $_ENV['TRACE_HOME_URL'] ?? $_SERVER['TRACE_HOME_URL'] ?? '';
    if (is_string($configuredHome) && $configuredHome !== '' && (str_starts_with($configuredHome, '/') || preg_match('#^https?://#i', $configuredHome))) {
      $homeUrl = $configuredHome;
    }
  }

  if (class_exists('\\zxf\\Trace\\Helpers\\ErrorPageRenderer')) {
    $isDCls = _t_dbg();
    $detailCls = '';
    if ($isDCls) {
      $detailCls = '<div class="d"><strong>文件：</strong>' . htmlspecialchars($file, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8') . ':' . (int) $line
        . '<br><strong>内存：</strong>' . htmlspecialchars(_t_mem(), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8')
        . '<br><strong>PHP：</strong>' . PHP_VERSION . '</div>';
    }
    // 联系我们链接：优先 trace.contact_url 配置（单一配置入口），未配置时再回退环境变量 TRACE_CONTACT_URL
    if (class_exists('\\zxf\\Trace\\Helpers\\EnvHelper')) {
      $cuCls = (string) \zxf\Trace\Helpers\EnvHelper::config('contact_url', '');
    } else {
      $cuCls = $_ENV['TRACE_CONTACT_URL'] ?? $_SERVER['TRACE_CONTACT_URL'] ?? '';
    }
    $contactCls = '';
    if (is_string($cuCls) && $cuCls !== '' && preg_match('#^(https?://|mailto:|tel:/+)#i', $cuCls)) {
      $contactCls = '<a href="' . htmlspecialchars($cuCls, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8') . '" class="btn btn-ghost" target="_blank" rel="noopener">联系我们</a>';
    }
    $sugCls = $sug !== '' ? '<div class="sg">💡 ' . htmlspecialchars($sug, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8') . '</div>' : '';
    $htmlCls = \zxf\Trace\Helpers\ErrorPageRenderer::fallback(
      ['safeTitle' => $badge, 'safeMessage' => $msg, 'safeHomeUrl' => $homeUrl, 'code' => $code, 'isDebugFlag' => $isDCls ? '1' : '0'],
      ['suggestion' => $sugCls, 'detail' => $detailCls, 'contact' => $contactCls, 'traceId' => htmlspecialchars((string) ($_trace_id ?? ''), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'), 'timestamp' => date('Y-m-d H:i:s')]
    );
    if ($htmlCls !== null && $htmlCls !== '') {
      echo $htmlCls;
      return;
    }
  }

  // 回退：极简 HTML（模板文件不可读时的最后手段）
  $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
  echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>' . $esc($badge) . ' - ' . $code
    . '</title></head><body style="background:#0b1a2b;color:#e0f0ff;text-align:center;padding:60px;font-family:system-ui,sans-serif">'
    . '<h1>' . $code . '</h1><p>' . $esc($msg) . '</p></body></html>';
}

/* ═══ 错误处理器 ═══
 * 注意：bootstrap.php 在宿主 CLI（artisan、队列、单元测试）下也会被 Composer autoload 加载。
 * 在 CLI 下不得接管 PHP 的错误/异常/signals，否则会破坏 artisan 报错输出与 PHPUnit/Pest 的异常捕获；
 * 也不应 fork 子进程。因此 CLI 下仅注册函数定义与兼容别名，不调用 set_error_handler/set_exception_handler。
 */
if (PHP_SAPI !== 'cli') {
  /* ═══ 错误处理器 ═══ */
  set_error_handler(function(int $s, string $m, string $f, int $l) {
    global $_trace_last, $_trace_crit, $_trace_child, $_trace_id;

    // 对通知和弃用类错误：完全静默，阻止 PHP 默认输出到浏览器
    $ignoreTypes = [E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED];
    if (defined('E_STRICT')) { $ignoreTypes[] = E_STRICT; }

    if (in_array($s, $ignoreTypes, true)) {
      // 调试模式下记录到错误日志，但绝不输出到浏览器
      if (_t_dbg()) {
        @error_log("[Trace][Notice/Deprecated] {$m} in {$f}:{$l}");
      }
      return true; // ★ 返回 true 阻止 PHP 默认错误输出
    }

    $c = _t_crit($m);
    if ($_trace_crit && !$c) return true; // 已有关键错误且当前非关键，静默忽略

    // 非关键警告只记录日志（调试模式），不覆盖 $_trace_last，避免影响后续真正异常的渲染状态
    if (! $c && in_array($s, [E_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_RECOVERABLE_ERROR], true)) {
      if (_t_dbg()) {
        @error_log("[Trace][Warning] {$m} in {$f}:{$l}");
      }
      return true;
    }

    $_trace_last = ['type'=>_t_names($s),'code'=>$s,'message'=>$m,'file'=>$f,'line'=>$l,'time'=>date('Y-m-d H:i:s'),'eid'=>$_trace_id,'critical'=>$c];
    if ($c) { $_trace_crit = true; $_trace_last['handled'] = true; }

    // ★ 对所有非忽略错误都返回 true，阻止 PHP 默认错误输出
    // Trace 会在 shutdown 或 FallbackExceptionHandler 中统一渲染
    return true;
  });

  /* ═══ 异常处理器 ═══ */
  set_exception_handler(function(\Throwable $e) {
    global $_trace_last, $_trace_child, $_trace_id;

    // 临时关闭 PHP 错误显示，防止异常处理期间产生额外输出（不永久修改 error_reporting）
    @ini_set('display_errors', '0');

    $_trace_last = ['type'=>get_class($e),'code'=>$e->getCode() ?: 500,'message'=>$e->getMessage(),'file'=>$e->getFile(),'line'=>$e->getLine(),'time'=>date('Y-m-d H:i:s'),'eid'=>$_trace_id,'handled'=>true];
    if (!$_trace_child) {
      // ★ 根据异常类型映射 HTTP 状态码，避免所有异常一律显示 500
      // （如 404/403/422 等客户端错误应保留真实状态码）
      $code = 500;
      if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
        $code = $e->getStatusCode();
      } else {
        $rawCode = $e->getCode();
        if (is_int($rawCode) && $rawCode >= 100 && $rawCode < 600) {
          $code = $rawCode;
        }
      }
      _t_render($code, get_class($e), $e->getMessage(), '请检查代码逻辑', $e->getFile(), $e->getLine());
      exit(1);
    }
  });

  /* ═══ Shutdown + 内存预留 ═══ */
  $_trace_mem = str_repeat('x', 192 * 1024);
  register_shutdown_function(function() use (&$_trace_mem) {
    global $_trace_last, $_trace_crit, $_trace_id;
    $_trace_mem = '';
    $e = error_get_last();

    // ★ 关键：shutdown 阶段再次确保 PHP 错误显示已关闭
    // 防止致命错误触发前已有 deprecated/notice 输出污染页面
    @ini_set('display_errors', '0');

    // 正常请求已输出完整响应（尤其 Laravel 响应已 send）时，不再重复渲染
    if (headers_sent()) {
      return;
    }

    // ★ 关键修复：一旦检测到错误并渲染，立即 exit(1) 阻止后续所有输出
    // 防止 PHP/Laravel 的默认错误显示与 Trace 的拦截页面重叠

    // 1) 关键警告（资源耗尽）
    if ($_trace_crit && $_trace_last !== null) {
      $d = $_trace_last;
      _t_render(500, 'RESOURCE_EXHAUSTED', $d['message'] ?? '资源耗尽', '请优化资源使用', $d['file'] ?? '', $d['line'] ?? 0);
      exit(1);
    }

    // 2) 已拦截的异常（仅处理由 bootstrap 异常处理器捕获的，不包括普通警告）
    if ($_trace_last !== null && !empty($_trace_last['type']) && !empty($_trace_last['handled'])) {
      $d = $_trace_last;
      // 使用记录的状态码（若为合法 HTTP 状态码则保留，否则回退 500）
      $rawCode = $d['code'] ?? 0;
      $code = (is_int($rawCode) && $rawCode >= 100 && $rawCode < 600) ? $rawCode : 500;
      _t_render($code, $d['type'], $d['message'] ?? '错误', '请检查代码', $d['file'] ?? '', $d['line'] ?? 0);
      exit(1);
    }

    // 3) 致命错误（内存耗尽/超时/编译错误）
    if ($e !== null && _t_fatal($e['type'])) {
      _t_render(
        match($e['type']) { E_ERROR => 507, default => 500 },
        _t_names($e['type']),
        $e['message'] ?? '致命错误',
        '请检查错误日志',
        $e['file'] ?? '',
        $e['line'] ?? 0
      );
      exit(1);
    }
  });

  /* ═══ 进程隔离 ═══
   * 注意：该机制仅在明确配置 TRACE_PROCESS_ISOLATION=1 时启用。
   * 默认禁用：在 PHP-FPM / 常驻进程（Octane）下 fork 会复制连接句柄、放大内存，
   * 且与代理/超时设置冲突，可能破坏正常请求生命周期。
   */
  if(getenv('TRACE_PROCESS_ISOLATION') === '1'
    &&PHP_SAPI!=='cli'&&PHP_OS_FAMILY!=='Windows'
    &&function_exists('pcntl_fork')&&function_exists('pcntl_waitpid')
    &&function_exists('pcntl_wifsignaled')&&function_exists('pcntl_wtermsig')
    &&function_exists('posix_kill')) {
    $pid=@pcntl_fork();
    if($pid===0){global $_trace_child;$_trace_child=true;}
    elseif($pid>0){
      $t=120;$s=time();$st=null;$r=0;
      $tf=sys_get_temp_dir().'/ts_'.$_trace_id.'.json';
      while(time()-$s<$t){$r=@pcntl_waitpid($pid,$st,WNOHANG);if($r===-1||$r>0)break;usleep(100000);}
      if($r===0){@posix_kill($pid,SIGKILL);@pcntl_waitpid($pid,$st,0);_t_render(504,'PROCESS_TIMEOUT','脚本超时(120s): 深层嵌套(scenario_33)或无限递归(scenario_35)',"1) 减少嵌套\n2) 检查递归终止条件\n3) 增加 memory_limit");exit(1);}
      $cd=[];
      if(file_exists($tf)){$d=@file_get_contents($tf);@unlink($tf);if(!empty($d))$cd=json_decode($d,true)?:[];}
      if(pcntl_wifsignaled($st)){
        $sig=pcntl_wtermsig($st);$_S=[];
        $_S[11]=['code'=>500,'type'=>'SEGFAULT','msg'=>'SIGSEGV: 深层嵌套(scenario_33)或无限递归(scenario_35)','sug'=>"1) 减少嵌套层级\n2) 检查递归终止\n3) 增加 memory_limit"];
        $_S[6]=['code'=>500,'type'=>'ABORTED','msg'=>'SIGABRT: 内存耗尽','sug'=>"1) 增加 memory_limit\n2) 优化内存\n3) 检查扩展泄漏"];
        $_S[9]=['code'=>502,'type'=>'OOM_KILL','msg'=>'SIGKILL: OOM Killer 杀死','sug'=>"1) 增加 memory_limit\n2) 减少大数组\n3) 检查泄漏"];
        $_S[15]=['code'=>502,'type'=>'TERMED','msg'=>'SIGTERM: 进程终止','sug'=>'检查长耗时操作'];
        $inf=$_S[$sig]??['code'=>500,'type'=>"SIG{$sig}",'msg'=>"信号 {$sig} 终止",'sug'=>'检查日志'];
        if(!empty($cd['message']))$inf['msg']=$cd['message'];
        _t_render($inf['code'],$inf['type'],$inf['msg'],$inf['sug'],$cd['file']??'',$cd['line']??0);
        exit(1);
      }
      if(pcntl_wifexited($st)){$ec=pcntl_wexitstatus($st);if($ec!==0&&empty($cd)){_t_render(500,'EXIT_ERROR',"退出码 {$ec}",'请检查日志');exit(1);}}
      exit(0);
    }
  }
}

/* ── 兼容别名（供 BootErrorHandler 等使用）── */
if (!function_exists('_trace_is_fatal')) { function _trace_is_fatal(int $t): bool { return _t_fatal($t); } }
if (!function_exists('_trace_err_name')) { function _trace_err_name(int $n): string { return _t_names($n); } }
if (!function_exists('_trace_debug')) { function _trace_debug(): bool { return _t_dbg(); } }
if (!function_exists('_trace_clean_buf')) { function _trace_clean_buf(): void { _t_clean(); } }

/* 加载 BootErrorHandler 补充（Blade 渲染） */
if(class_exists('\zxf\Trace\BootErrorHandler')){
  \zxf\Trace\BootErrorHandler::initFromBootstrap($_trace_id,$_trace_last,$_trace_crit,$_trace_child);
}