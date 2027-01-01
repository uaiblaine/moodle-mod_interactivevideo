# VR_legacy_clear_charged_nothing: A cleared interaction a row recorded without an xp is charged nothing.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$charge = min($unattributed, (float) ($configured[$id] ?? 0));~;
    $to = q~$charge = 0.0;~;
}
s/\Q$from\E/$to/;
