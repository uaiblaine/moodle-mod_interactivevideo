# VS28_no_choice_to_tick: a registered source is no choice of the setting.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    $sources[$sourcetype] ??= s($sourcename);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
