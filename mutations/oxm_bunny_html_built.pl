# OXM_BUNNY_HTML_BUILT: Bunny's player puts the provider's html into the page again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$(`#${node}`).replaceWith(buildIframe(node, embed.src.replace(/iframe\./g, 'player.'), IFRAME_ATTRIBUTES));~;
    $to = q~$(`#${node}`).replaceWith(data.html);~;
}
s/\Q$from\E/$to/;
