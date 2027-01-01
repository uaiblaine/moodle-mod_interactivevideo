# NLX_full_name_in_page_context: The alternative full name is decided in the page's context.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~has_capability('moodle/site:viewfullnames', $context)~;
    $to = q~has_capability('moodle/site:viewfullnames', $page->context)~;
}
s/\Q$from\E/$to/;
