# FSW_manage_poster_alt_raw: The manage table puts the raw formatted name into the poster's alt.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~alt="${escapeHtml(plainText(row.title))}"~;
    $to = q~alt="${row.title}"~;
}
s/\Q$from\E/$to/;
