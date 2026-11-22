# VK_state_walks_timecreated: The incremental state pass walks the creation time.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~self::read_window($sweep, 'interactivevideo_completion', 'timecompleted', $cursor)~;
    $to0 = q~self::read_window($sweep, 'interactivevideo_completion', 'timecreated', $cursor)~;
    $from1 = q~self::window_rows_sql($sweep, 'timecompleted', $cursor, $last)~;
    $to1 = q~self::window_rows_sql($sweep, 'timecreated', $cursor, $last)~;
}
s/\Q$from0\E/$to0/;
s/\Q$from1\E/$to1/;
