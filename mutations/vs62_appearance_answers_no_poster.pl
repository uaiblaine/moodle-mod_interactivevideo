# VS62_appearance_answers_no_poster: the appearance form answers the generated image.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$data->posterimage = \mod_interactivevideo\local\videosource\dispatch::fallback_poster($cm);~;
    $to = q~$data->posterimage = $GLOBALS['OUTPUT']->get_generated_image_for_id($cmid);~;
}
s/\Q$from\E/$to/;
