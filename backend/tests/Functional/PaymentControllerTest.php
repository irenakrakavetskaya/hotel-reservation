<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Payment\Service\PaymentService;
use App\Domain\Reservation\Exception\ReservationCancellationConflictException;
use App\Domain\User\Entity\User;
use App\Infrastructure\Cache\CacheScopes;
use App\Infrastructure\Cache\ReadCacheVersionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

final class PaymentControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('TRUNCATE TABLE room_type_inventory, reservation, room_type, hotel, app_user RESTART IDENTITY CASCADE');
    }

    public function testItProcessesApprovedPaymentForPendingReservation(): void
    {
        $client = $this->client;
        ['token' => $token, 'userId' => $userId] = $this->createAuthenticatedUser('buyer@example.com');
        $reservationId = $this->seedPendingReservation($userId);

        $client->request(
            'POST',
            '/v1/payments',
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['reservationID' => $reservationId, 'approved' => true], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(200);
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($reservationId, $payload['reservationId']);
        self::assertSame('paid', $payload['status']);
        self::assertSame(2, $this->totalReserved());
    }

    public function testRejectedPaymentReleasesInventoryAndLaterCancelDoesNotReleaseTwice(): void
    {
        $client = $this->client;
        ['token' => $token, 'userId' => $userId] = $this->createAuthenticatedUser('decline@example.com');
        $reservationId = $this->seedPendingReservation($userId);
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'];

        self::assertSame(2, $this->totalReserved());

        $client->request('POST', '/v1/payments', server: $server, content: json_encode(['reservationID' => $reservationId, 'approved' => false], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(200);
        self::assertSame('rejected', json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame(0, $this->totalReserved());

        // Repeating the decline is idempotent and must not release again.
        $client->request('POST', '/v1/payments', server: $server, content: json_encode(['reservationID' => $reservationId, 'approved' => false], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->totalReserved());

        $client->request('DELETE', '/v1/reservations/' . $reservationId, server: $server);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->totalReserved());
    }

    public function testRejectedPaymentInvalidatesWarmedAvailabilityCacheAndAllowsBooking(): void
    {
        $this->client->disableReboot();
        self::getContainer()->set('cache.app', new TraceableAdapter(new class extends ArrayAdapter {
            public function reset(): void {}
        }));
        ['userId' => $userId, 'token' => $token] = $this->createAuthenticatedUser('cache-decline@example.com');
        $start = (new \DateTimeImmutable('today'))->modify('+30 days');
        $end = $start->modify('+2 days');
        $reservationId = $this->seedPendingReservation($userId, $start);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE room_type_inventory SET total_inventory = 1');
        $connection->executeStatement('INSERT INTO room_type_rate (hotel_id, room_type_id, date, price, updated_at) SELECT hotel_id, room_type_id, date, 10000, now() FROM room_type_inventory');
        $row = $connection->fetchAssociative('SELECT hotel_id, room_type_id FROM reservation WHERE id = ?', [$reservationId]);
        self::assertIsArray($row);
        $hotelId = (int) $row['hotel_id'];
        $roomTypeId = (int) $row['room_type_id'];

        $availabilityUrl = sprintf('/v1/hotels/%d/room-types/%d/availability?startDate=%s&endDate=%s&roomCount=1', $hotelId, $roomTypeId, $start->format('Y-m-d'), $end->format('Y-m-d'));
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'];
        $this->client->request('GET', $availabilityUrl);
        self::assertResponseIsSuccessful();
        $before = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($before['canBook']);
        $versions = self::getContainer()->get(ReadCacheVersionService::class);
        $scope = CacheScopes::availabilityRead($hotelId, $roomTypeId);
        $version = $versions->getVersion($scope);
        $payment = json_encode(['reservationID' => $reservationId, 'approved' => false], JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/v1/payments', server: $server, content: $payment);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($version + 1, $versions->getVersion($scope));
        $this->client->request('GET', $availabilityUrl);
        self::assertResponseIsSuccessful();
        $after = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($after['canBook']);

        $this->client->request('POST', '/v1/reservations', server: $server, content: json_encode([
            'reservationID' => Uuid::v7()->toRfc4122(),
            'hotelID' => $hotelId,
            'roomTypeID' => $roomTypeId,
            'startDate' => $start->format('Y-m-d'),
            'endDate' => $end->format('Y-m-d'),
            'roomCount' => 1,
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $this->client->request('POST', '/v1/payments', server: $server, content: $payment);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $this->totalReserved());
    }

    public function testApprovedPaymentDoesNotInvalidateAvailability(): void
    {
        ['userId' => $userId] = $this->createAuthenticatedUser('cache-approval@example.com');
        $approvedId = $this->seedPendingReservation($userId);
        $connection = self::getContainer()->get(Connection::class);
        $row = $connection->fetchAssociative('SELECT hotel_id, room_type_id FROM reservation WHERE id = ?', [$approvedId]);
        self::assertIsArray($row);
        $scope = CacheScopes::availabilityRead((int) $row['hotel_id'], (int) $row['room_type_id']);
        $versions = self::getContainer()->get(ReadCacheVersionService::class);
        $payments = self::getContainer()->get(PaymentService::class);
        $version = $versions->getVersion($scope);
        $payments->processReservationPayment(Uuid::fromString($approvedId), true);
        self::assertSame($version, $versions->getVersion($scope));
    }

    public function testRolledBackRejectionDoesNotInvalidateAvailability(): void
    {
        ['userId' => $userId] = $this->createAuthenticatedUser('cache-rollback@example.com');
        $reservationId = $this->seedPendingReservation($userId);
        $connection = self::getContainer()->get(Connection::class);
        $row = $connection->fetchAssociative('SELECT hotel_id, room_type_id FROM reservation WHERE id = ?', [$reservationId]);
        self::assertIsArray($row);
        $scope = CacheScopes::availabilityRead((int) $row['hotel_id'], (int) $row['room_type_id']);
        $versions = self::getContainer()->get(ReadCacheVersionService::class);
        $payments = self::getContainer()->get(PaymentService::class);
        $version = $versions->getVersion($scope);
        $connection->executeStatement("DELETE FROM room_type_inventory WHERE date = '2026-10-02'");
        try {
            $payments->processReservationPayment(Uuid::fromString($reservationId), false);
            self::fail('A partial inventory release must fail.');
        } catch (ReservationCancellationConflictException) {
            self::assertSame($version, $versions->getVersion($scope));
            self::assertSame('pending', $connection->fetchOne('SELECT status FROM reservation WHERE id = ?', [$reservationId]));
            self::assertSame(1, $this->totalReserved());
        }
    }

    public function testPaymentForExpiredReservationReturnsSpecificConflict(): void
    {
        ['token' => $token, 'userId' => $userId] = $this->createAuthenticatedUser('expired-payment@example.com');
        $id = $this->seedPendingReservation($userId);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE reservation SET status = 'expired' WHERE id = ?", [$id]);
        $connection->executeStatement('UPDATE room_type_inventory SET total_reserved = 0');

        foreach ([true, false] as $approved) {
            $this->client->request('POST', '/v1/payments', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'], content: json_encode(['reservationID' => $id, 'approved' => $approved], JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(409);
            $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('reservation_expired', $payload['code']);
            self::assertSame(0, $this->totalReserved());
        }
    }

    public function testItRequiresAuthentication(): void
    {
        $client = $this->client;

        $client->request(
            'POST',
            '/v1/payments',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['reservationID' => Uuid::v7()->toRfc4122(), 'approved' => true], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(401);
    }

    public function testItValidatesRequestPayload(): void
    {
        $client = $this->client;
        ['token' => $token] = $this->createAuthenticatedUser('buyer2@example.com');

        $client->request(
            'POST',
            '/v1/payments',
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['reservationID' => 'not-a-uuid', 'approved' => 'yes'], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return array{token: string, userId: int}
     */
    private function createAuthenticatedUser(string $email): array
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        /** @var UserPasswordHasherInterface $passwordHasher */
        $passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        /** @var JWTTokenManagerInterface $tokenManager */
        $tokenManager = self::getContainer()->get(JWTTokenManagerInterface::class);

        $hashingUser = new User($email, 'placeholder');
        $hashedPassword = $passwordHasher->hashPassword($hashingUser, 'secret-password');
        $user = new User($email, $hashedPassword);

        $entityManager->persist($user);
        $entityManager->flush();

        return [
            'token' => $tokenManager->create($user),
            'userId' => $user->getId(),
        ];
    }

    private function seedPendingReservation(int $userId, ?\DateTimeImmutable $start = null): string
    {
        $start ??= new \DateTimeImmutable('2026-10-01');
        $end = $start->modify('+2 days');
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO hotel (name, address, city, country, star_rating, description, amenities, created_at, updated_at)
                VALUES ('Hotel Alpha', 'Street 1', 'City', 'Country', 4, 'desc', '[]'::jsonb, now(), now())
                SQL,
        );

        $hotelId = (int) $connection->lastInsertId();

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO room_type (hotel_id, name, description, max_occupancy, base_price, amenities, created_at, updated_at)
                VALUES (:hotelId, 'Standard', 'desc', 2, 10000, '[]'::jsonb, now(), now())
                SQL,
            ['hotelId' => $hotelId],
        );

        $roomTypeId = (int) $connection->lastInsertId();
        $reservationId = Uuid::v7()->toRfc4122();

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO reservation
                    (id, user_id, hotel_id, room_type_id, start_date, end_date, room_count, status, total_price, created_at, updated_at)
                VALUES
                    (:id, :userId, :hotelId, :roomTypeId, :startDate, :endDate, 1, 'pending', 10000, CURRENT_TIMESTAMP(0), CURRENT_TIMESTAMP(0))
                SQL,
            [
                'id' => $reservationId,
                'userId' => $userId,
                'hotelId' => $hotelId,
                'roomTypeId' => $roomTypeId,
                'startDate' => $start->format('Y-m-d'),
                'endDate' => $end->format('Y-m-d'),
            ],
        );

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO room_type_inventory (hotel_id, room_type_id, date, total_inventory, total_reserved, updated_at)
                VALUES (:hotelId, :roomTypeId, :firstDate, 10, 1, now()), (:hotelId, :roomTypeId, :secondDate, 10, 1, now())
                SQL,
            [
                'hotelId' => $hotelId,
                'roomTypeId' => $roomTypeId,
                'firstDate' => $start->format('Y-m-d'),
                'secondDate' => $start->modify('+1 day')->format('Y-m-d'),
            ],
        );

        return $reservationId;
    }

    private function totalReserved(): int
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return (int) $connection->fetchOne('SELECT COALESCE(SUM(total_reserved), 0) FROM room_type_inventory');
    }
}
