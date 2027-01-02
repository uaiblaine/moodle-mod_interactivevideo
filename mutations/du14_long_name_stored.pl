# DU14_long_name_stored: a name is stored as long as it came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $video->name = core_text::substr($video->name, 0, 255);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
