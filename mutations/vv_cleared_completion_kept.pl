# VV_cleared_completion_kept: The merge keeps the earliest completion instant after a clear left the union incomplete.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$removedbyclear
                && !\interactivevideo_util::is_progress_complete(~;
    $to = q~false
                && !\interactivevideo_util::is_progress_complete(~;
}
s/\Q$from\E/$to/;
