# VS21_name_throws_through: a source that cannot name itself ends the settings page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$names[$type] = $source->name();
            } catch (\Throwable $e) {~;
    $to = q~$names[$type] = $source->name();
            } catch (\LogicException $e) {~;
}
s/\Q$from\E/$to/;
