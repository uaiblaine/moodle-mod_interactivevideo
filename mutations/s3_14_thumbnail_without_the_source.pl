# S314_thumbnail_without_the_source.
BEGIN {
    $from = q~return videosource\dispatch::image_url($cmid, $videourl, 'thumbnail')~;
    $to = q~return null~;
}
s/\Q$from\E/$to/;
