# R10_label_targets_kept: for and form survive, so provider markup can name a control or form of the page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        'for', 'form',~;
    $to = q~~;
}
s/\Q$from\E/$to/;
