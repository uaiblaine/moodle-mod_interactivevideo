# PMQ_IFRAME_PREVIEW_SELECTOR: The iframe editor builds the provider's html through $() again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~let embed = $.parseHTML(data.html);~;
    $to = q~let embed = $(data.html);~;
}
s/\Q$from\E/$to/;
