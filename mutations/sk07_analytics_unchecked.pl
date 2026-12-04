# SK07_analytics_unchecked: The inline analytics percentage is printed as stored.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($analyticsitem && is_numeric($analyticsitem->percentage ?? null)) {
                $datafortemplate['analytics'] = min(max((float) $analyticsitem->percentage, 0.0), 100.0);
~;
    $to = q~            if ($analyticsitem) {
                $datafortemplate['analytics'] = $analyticsitem->percentage;
~;
}
s/\Q$from\E/$to/;
