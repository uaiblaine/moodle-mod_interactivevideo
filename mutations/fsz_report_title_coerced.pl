# FSZ_report_title_coerced: The report dialogue reads the link's name with data(), which coerces it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$(this).attr('data-title')~;
    $to = q~$(this).data('title')~;
}
s/\Q$from\E/$to/;
