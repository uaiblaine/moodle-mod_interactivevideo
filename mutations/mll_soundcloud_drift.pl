# MLL_SOUNDCLOUD_DRIFT: the PHP copy of SoundCloud's lookup URL drifts from the player's.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return ['https://soundcloud.com/oembed?format=json&url=' . self::encode_uri_component($url)];~;
    $to = q~return ['https://soundcloud.com/oembed?url=' . self::encode_uri_component($url)];~;
}
s/\Q$from\E/$to/;
