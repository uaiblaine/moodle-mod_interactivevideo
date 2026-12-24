# AU35_FILES_INTO_A_SETTLED_COURSE: a course that keeps its defaults gets the files of others.
BEGIN {
    $from = q~        if ($this->settingscourse === null) {
            return;
        }
        $oldcontextid~;
    $to = q~        $oldcontextid~;
}
s/\Q$from\E/$to/;
