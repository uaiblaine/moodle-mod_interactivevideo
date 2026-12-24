# AU20_QUICK_SAVE_RAISES_NO_EVENT: the quick settings raise no update event.
BEGIN {
    $from = q~        \core\event\course_module_updated::create_from_cm($cm, $this->get_context_for_dynamic_submission())->trigger();
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
