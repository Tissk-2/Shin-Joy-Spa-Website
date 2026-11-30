<?php

namespace Tests\Unit;

use App\Support\Bookings\BookingReference;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\TestCase;

class BookingReferenceTest extends TestCase
{
    public function test_generated_references_are_11_character_unambiguous_codes(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $reference = BookingReference::generate();

            $this->assertSame(11, strlen($reference));
            $this->assertMatchesRegularExpression('/\ASJ-[2-9A-HJKMNP-Z]{8}\z/', $reference);
            $this->assertMatchesRegularExpression('/\ASJ-[^01ILO]+\z/', $reference);
        }
    }

    public function test_is_collision_distinguishes_reference_constraints_from_other_errors(): void
    {
        $sqliteCollision = $this->queryException('23000', 'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: bookings.reference');
        $mysqlCollision = $this->queryException('23000', "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'SJ-ABCDEFGH' for key 'bookings.bookings_reference_unique'");
        $submissionKeyCollision = $this->queryException('23000', 'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: bookings.user_id, bookings.submission_key');
        $otherError = $this->queryException('42S02', 'SQLSTATE[42S02]: Base table or view not found');

        $this->assertTrue(BookingReference::isCollision($sqliteCollision));
        $this->assertTrue(BookingReference::isCollision($mysqlCollision));
        $this->assertFalse(BookingReference::isCollision($submissionKeyCollision));
        $this->assertFalse(BookingReference::isCollision($otherError));
    }

    public function test_retry_on_collision_retries_up_to_the_attempt_limit(): void
    {
        $attempts = 0;
        $result = BookingReference::retryOnCollision(function () use (&$attempts): string {
            $attempts++;
            if ($attempts < 3) {
                throw $this->queryException('23000', 'UNIQUE constraint failed: bookings.reference');
            }

            return 'SJ-RETRY234';
        });

        $this->assertSame(3, $attempts);
        $this->assertSame('SJ-RETRY234', $result);

        $exhausted = 0;
        try {
            BookingReference::retryOnCollision(function () use (&$exhausted): never {
                $exhausted++;

                throw $this->queryException('23000', 'UNIQUE constraint failed: bookings.reference');
            });
            $this->fail('Expected QueryException after max attempts.');
        } catch (QueryException) {
            $this->assertSame(BookingReference::MAX_ATTEMPTS, $exhausted);
        }
    }

    private function queryException(string $sqlState, string $message): QueryException
    {
        $previous = new PDOException($message);
        $previous->errorInfo = [$sqlState, 19, $message];

        return new QueryException('sqlite', 'insert into "bookings"', [], $previous);
    }
}
