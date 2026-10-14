# J_restore_rebuilds_any_context: Rebuild a content bank item from any context, whose files the backup does not carry.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!$samecourse && isset($data->cbname) && $incoursecontext) {~;
    $to = q~        if (!$samecourse && isset($data->cbname)) {~;
}
s/\Q$from\E/$to/;
