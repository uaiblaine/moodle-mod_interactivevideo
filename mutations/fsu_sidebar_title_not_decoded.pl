# FSU_sidebar_title_not_decoded: The sidebar tooltip joins the formatted title to its HTML without decoding it to text.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~${escapeHtml(plainText(annotation.formattedtitle))}~;
    $to = q~${annotation.formattedtitle}~;
}
s/\Q$from\E/$to/;
