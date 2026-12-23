# RL_no_completion_after_commit: Re-derive no activity completion after a merge or a repair.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $updatestate ? COMPLETION_UNKNOWN : null
        )->progress;~;
    $to = q~            null
        )->progress;~;
}
s/\Q$from\E/$to/;
