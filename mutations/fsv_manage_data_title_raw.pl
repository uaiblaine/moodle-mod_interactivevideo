# FSV_manage_data_title_raw: The manage table puts the raw formatted name into data-title.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~data-title="${escapeHtml(plainText(row.title))}"~;
    $to = q~data-title="${row.title}"~;
}
s/\Q$from\E/$to/;
