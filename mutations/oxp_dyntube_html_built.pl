# OXP_DYNTUBE_HTML_BUILT: DynTube's player builds its iframe as a template again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$(`#${node}`).replaceWith(buildIframe(node, src, IFRAME_ATTRIBUTES));~;
    $to = q~$(`#${node}`).replaceWith(`<iframe id="${node}" src="${src}"></iframe>`);~;
}
s/\Q$from\E/$to/;
