# TP01_http_hop_kept: An oEmbed endpoint or a redirect is followed over plain http.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $url = self::upgrade_to_https($url);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
