# TB_task_no_course_access: a suspended requester still gets the file.
BEGIN {
    $from = q~            !can_access_course($course, null, '', true)
            || ~;
    $to = q~            ~;
}
s/\Q$from\E/$to/;
