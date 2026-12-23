# LR08_pass_rates_the_row_it_read: a rating pass rates each learner from the row read when it began.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $progress = $source->current_progress($row);~;
    $to = q~                $progress = $row;~;
}
s/\Q$from\E/$to/;
