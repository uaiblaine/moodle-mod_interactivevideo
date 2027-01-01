# FSE_filter_label_raw: The filter box interpolates its label unescaped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~${escapeHtml(element.text)}</label>~;
    $to = q~${element.text}</label>~;
}
s/\Q$from\E/$to/;
