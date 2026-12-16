# VS38_plays_throws_through.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return $source->plays_in($context);
        } catch (\Throwable $e) {~;
    $to = q~return $source->plays_in($context);
        } catch (\DomainException $e) {~;
}
s/\Q$from\E/$to/;
