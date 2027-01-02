# DU9_cached_page_served: the course revision stops at the copies cached before the rollback.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        rebuild_course_cache($courseid, true);
    } catch (Throwable $failure) {
~;
    $to = q~    } catch (Throwable $failure) {
~;
}
s/\Q$from\E/$to/;
