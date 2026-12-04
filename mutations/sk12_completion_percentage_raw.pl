# SK12_completion_percentage_raw: A posted completion percentage is stored as sent.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (is_numeric($detail->percentage)) {
                $detail->percentage = min(max((float) $detail->percentage, 0.0), 100.0);
            } else {
                unset($detail->percentage);
            }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
