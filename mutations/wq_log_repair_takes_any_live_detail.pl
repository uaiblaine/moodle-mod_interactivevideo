# WQ_log_repair_takes_any_live_detail: Any live detail reads as a finished completion, an unfinished one included.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!self::is_finished_completion($decoded)) {~;
    $to = q~if (!empty($decoded->deleted)) {~;
}
s/\Q$from\E/$to/;
