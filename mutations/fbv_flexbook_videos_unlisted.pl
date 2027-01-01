# fbv_flexbook_videos_unlisted
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$modname === 'flexbook' && !class_exists($class)~;
    $to = q~false~;
}
s/\Q$from\E/$to/;
