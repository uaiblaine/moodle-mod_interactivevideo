# S307_posted_video_needs_a_file.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($sourcevideo === null && $data['source'] == 'file') {~;
    $to = q~if ($data['source'] == 'file') {~;
}
s/\Q$from\E/$to/;
