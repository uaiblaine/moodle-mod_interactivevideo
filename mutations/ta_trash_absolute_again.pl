# TA_trash_absolute_again: The default report renderer draws its icon with position-absolute again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~text-danger iv-report-cell-action delete-cell" `~;
    $to = q~text-danger position-absolute delete-cell" `~;
}
s/\Q$from\E/$to/;
