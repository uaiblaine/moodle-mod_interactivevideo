# PMO_RUTUBE_RAW_RATIO: Rutube divides the embed's width by its height whatever they hold.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            const ratio = aspectRatio(iframeFromHtml(data.html, EMBED_HOSTS));
            if (ratio !== null) {
                self.aspectratio = ratio;
            }~;
    $to = q~            const embed = iframeFromHtml(data.html, EMBED_HOSTS);
            if (embed) {
                self.aspectratio = embed.width / embed.height;
            }~;
}
s/\Q$from\E/$to/;
