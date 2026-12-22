# VS60_reset_stores_the_shown_poster: a reset stores the poster it only shows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                if ($changed) {
~;
    $to = q~                if ($changed) {
                    $cmdata->posterimage = $cmdata->posterimage ?: \mod_interactivevideo\local\videosource\dispatch::fallback_poster($cm);
~;
}
s/\Q$from\E/$to/;
