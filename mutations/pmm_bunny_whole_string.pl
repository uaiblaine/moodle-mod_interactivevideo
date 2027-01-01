# PMM_BUNNY_WHOLE_STRING: Bunny's player replaces "iframe." anywhere in the address again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~buildIframe(node, playerAddress(embed.src), IFRAME_ATTRIBUTES)~;
    $to = q~buildIframe(node, embed.src.replace(/iframe\./g, 'player.'), IFRAME_ATTRIBUTES)~;
}
s/\Q$from\E/$to/g;
