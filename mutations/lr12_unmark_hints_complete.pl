# LR12_unmark_hints_complete: an un-mark tells core the activity is complete, so its completion stays.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $updatestate ? ($markdone ? COMPLETION_COMPLETE : COMPLETION_UNKNOWN) : null,~;
    $to = q~            $updatestate ? COMPLETION_COMPLETE : null,~;
}
s/\Q$from\E/$to/;
