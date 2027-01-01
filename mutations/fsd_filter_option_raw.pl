# FSD_filter_option_raw: The filter box interpolates a menu option unescaped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~<option value="${escapeHtml(x)}">${escapeHtml(x)}</option>~;
    $to = q~<option value="${x}">${x}</option>~;
}
s/\Q$from\E/$to/;
