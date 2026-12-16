# VS23_detection_skips_sources: server-side detection asks only the built-in list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    if ($provided !== null) {
        return $provided;~;
    $to = q~    if (false) {
        return $provided;~;
}
s/\Q$from\E/$to/;
