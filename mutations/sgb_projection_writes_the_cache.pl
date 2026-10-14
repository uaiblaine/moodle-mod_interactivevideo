# SGB_projection_writes_the_cache: The projection works on the cached object itself rather than a copy.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$row = $isarray ? (object) $item : clone $item;~;
    $to = q~$row = $isarray ? (object) $item : $item;~;
}
s/\Q$from\E/$to/;
