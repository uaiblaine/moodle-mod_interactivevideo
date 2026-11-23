# PMS_SITE_HREF_RELATIVE: The shared check resolves a relative value against the current page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~new URL(value.trim())~;
    $to = q~new URL(value.trim(), window.location.href)~;
}
s/\Q$from\E/$to/;
