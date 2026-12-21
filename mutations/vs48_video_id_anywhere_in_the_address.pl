# VS48_video_id_anywhere_in_the_address.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!in_array(strtolower($videoid), array_map('strtolower', explode('/', $path)), true)) {~;
    $to = q~if (stripos($videourl, $videoid) === false) {~;
}
s/\Q$from\E/$to/;
