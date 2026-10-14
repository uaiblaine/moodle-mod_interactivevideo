# X_script_not_dropped: Take script out of the elements the sanitiser drops.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    'script', 'select',~;
    $to = q~    'select',~;
}
s/\Q$from\E/$to/;
