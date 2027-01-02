# DU16_placed_as_it_is_made: an activity is placed in the section before the others are made.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $DB->set_field('course_modules', 'instance', $instanceid, ['id' => $cmid]);
        $created[] = (object) [
~;
    $to = q~        $DB->set_field('course_modules', 'instance', $instanceid, ['id' => $cmid]);
        course_add_cm_to_section($uploadinfo->course, $cmid, $sectionid, $beforemod);
        $created[] = (object) [
~;
}
s/\Q$from\E/$to/;
