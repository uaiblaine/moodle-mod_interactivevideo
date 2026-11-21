# FTA_sink_text_no_quotes: escapeHtml() stops escaping quotes.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');~;
    $to = q~    ;~;
}
s/\Q$from\E/$to/;
