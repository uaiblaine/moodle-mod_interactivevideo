# VS63_quick_settings_answer_the_generated_image: the quick settings answer the generated image.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$data->posterimage = \mod_interactivevideo\local\videosource\dispatch::fallback_poster(
                get_fast_modinfo($courseid)->get_cm((int) $cm->id)
            );~;
    $to = q~$data->posterimage = $GLOBALS['OUTPUT']->get_generated_image_for_id($cm->id);~;
}
s/\Q$from\E/$to/;
