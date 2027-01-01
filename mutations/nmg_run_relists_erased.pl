# NMG_run_relists_erased: A run stores every failure it has seen at every window.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return !isset($listed[$key]) || $listed[$key] !== $entry;~;
    $to = q~return true;~;
}
s/\Q$from\E/$to/;
