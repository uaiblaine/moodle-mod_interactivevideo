# LR07_set_not_settled: a whole activity's grades are written and not checked again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            interactivevideo_settle_grades($moduleinstance, $grades, $batch);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
