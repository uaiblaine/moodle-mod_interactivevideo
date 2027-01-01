# NLU_window_action_writes: The action stores the posted window itself.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        echo json_encode(interactivevideo_util::store_video_window($cm, $modulecontext, $start, $end));~;
    $to = q~        $DB->set_field('interactivevideo', 'endtime', $end, ['id' => $id]);~;
}
s/\Q$from\E/$to/;
