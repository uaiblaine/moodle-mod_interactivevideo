# bs05_save_before_arrival: Save an upload whose file has not arrived.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!in_array($status['state'] ?? '', ['uploaded', 'attached'], true)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
