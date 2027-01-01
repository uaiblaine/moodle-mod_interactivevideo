# OXN_SOUNDCLOUD_HTML_BUILT: SoundCloud's player puts the provider's html into the page again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$(`#${node}`).replaceWith(buildIframe(node, embed.src, IFRAME_ATTRIBUTES));~;
    $to = q~$(`#${node}`).replaceWith(json.html);~;
}
s/\Q$from\E/$to/;
