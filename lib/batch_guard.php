<?php
/**
 * 长任务时间守卫（InfinityFree 10 秒执行上限适配）
 * ---------------------------------------------------------------------------
 * 在批量循环里每处理若干行调用一次；接近上限时返回 true，调用方优雅停止并
 * 提示剩余数据分批，而不是被主机强制中断（后者会产生半截数据和白屏）。
 */
function batch_time_up(float $softLimit = 8.0): bool {
    static $start = null;
    if ($start === null) $start = microtime(true);
    return (microtime(true) - $start) >= $softLimit;
}
