<?php

namespace CampusDrive\Infrastructure\Queue;

/**
 * Processes one type of job. The worker calls handle() and then:
 *  - complete()s the job when it returns,
 *  - release()s it with the exception's delay on RetryableJobException (fail() once attempts run out),
 *  - release()s it with a growing delay on PDOException or StorageException (temporary by nature),
 *  - fail()s it on PermanentJobException or any other Throwable.
 * Handlers must be idempotent: a job can run twice (crash after the work, before complete()).
 */
interface JobHandler
{
    public function type(): JobType;

    /**
     * @throws RetryableJobException
     * @throws PermanentJobException
     */
    public function handle(Job $job): void;
}
