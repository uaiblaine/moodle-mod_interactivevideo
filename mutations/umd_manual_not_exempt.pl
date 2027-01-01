# UMD_manual_not_exempt: an interaction tracked by hand follows the deletion settings.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($settings->completiontracking === 'manual') {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
