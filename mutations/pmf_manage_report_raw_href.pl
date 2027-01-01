# PMF_MANAGE_REPORT_RAW_HREF: The manage page's report link follows its data-href unchecked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const href = siteHref($(this).attr('data-href'));~;
    $to = q~const href = $(this).attr('data-href');~;
}
s/\Q$from\E/$to/;
