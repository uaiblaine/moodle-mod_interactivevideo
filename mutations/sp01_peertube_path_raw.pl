# SP01_peertube_path_raw: the PeerTube iframe takes the embed path its instance answered with.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const embed = embedUrl(domain, videoInfo.embedPath);~;
    $to = q~const embed = `https://${domain}${videoInfo.embedPath}`;~;
}
s/\Q$from\E/$to/;
