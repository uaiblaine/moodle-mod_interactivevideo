# UN_window_cap_ignored: The run reads windows past its cap.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($options['maxwindows'] > 0 && $summary['windows'] >= $options['maxwindows']) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
