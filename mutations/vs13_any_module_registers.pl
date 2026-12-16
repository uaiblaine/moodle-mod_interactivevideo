# VS13_any_module_registers: a source registers a player module of another plugin.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$component || !preg_match($owned, $source->player_module())) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
