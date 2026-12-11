# bs06_any_url_saved: Save an upload under a URL of another video.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($guid === null || $guid !== strtolower(trim($posted))) {~;
    $to = q~            if ($guid === null) {~;
}
s/\Q$from\E/$to/;
