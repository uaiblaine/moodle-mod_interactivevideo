# LCD_tracking_ignored: Offer the clear on an interaction without automatic completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (empty($settings->hascompletion) || in_array($settings->completiontracking, ['manual', 'none'], true)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
