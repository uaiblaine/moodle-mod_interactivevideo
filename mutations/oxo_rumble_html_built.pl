# OXO_RUMBLE_HTML_BUILT: Rumble's player builds the provider's html with jQuery again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const embed = iframeFromHtml(data.html, EMBED_HOSTS);~;
    $to = q~const embed = $(data.html);~;
}
s/\Q$from\E/$to/;
