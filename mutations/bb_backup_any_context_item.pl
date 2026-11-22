# BB_backup_any_context_item: Join the content bank row of an item whatever context it lives in.
# Literal text on both sides: \Q quotes the pattern. The bound parameter stays used so the SQL still runs.
BEGIN {
    $from = q~ON ai.contentid = cc.id AND cc.contextid = :cbcontextid~;
    $to = q~ON ai.contentid = cc.id AND 0 * :cbcontextid = 0~;
}
s/\Q$from\E/$to/;
