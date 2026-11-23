# OXR_RUTUBE_HTML_BUILT: Rutube's player builds the provider's html with jQuery again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const ratio = aspectRatio(iframeFromHtml(data.html, EMBED_HOSTS));~;
    $to = q~const ratio = aspectRatio($(data.html));~;
}
s/\Q$from\E/$to/;
