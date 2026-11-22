# STH_state_read_from_replica: The snapshot a run decides from is read wherever the replica routing sends it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$records = \interactivevideo_util::read_from_primary(function () use ($DB) {~;
    $to = q~$records = call_user_func(function () use ($DB) {~;
}
s/\Q$from\E/$to/;
