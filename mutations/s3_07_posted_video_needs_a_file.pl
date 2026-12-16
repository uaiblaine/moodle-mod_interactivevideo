# S307_posted_video_needs_a_file.
BEGIN {
    $from = q~if ($bunnyupload === null && $sourcevideo === null && $data['source'] == 'file') {~;
    $to = q~if ($bunnyupload === null && $data['source'] == 'file') {~;
}
s/\Q$from\E/$to/;
