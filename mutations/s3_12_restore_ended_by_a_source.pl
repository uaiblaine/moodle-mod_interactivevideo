# S312_restore_ended_by_a_source.
BEGIN {
    $from = q~} catch (\Throwable $e) {~;
    $to = q~} catch (\TypeError $e) {~;
    $n = 0;
}
s/\Q$from\E/++$n == 3 ? $to : $from/ge;
