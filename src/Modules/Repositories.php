<?php

declare(strict_types=1);

namespace App\Modules;

use App\Core\Storage\FileIntegrityLock;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\JsonRepository;
use App\Core\Storage\RepositoryInterface;

/**
 * The only place that builds repositories, so each collection always has the same
 * constraints. Moving to MySQL means changing this class.
 */
final class Repositories
{
    public function __construct(private readonly string $directory)
    {
    }

    public function departments(): RepositoryInterface
    {
        // managerId is unique because the ERD lets a user manage at most one department.
        return new JsonRepository('departments', $this->directory, unique: ['name', 'managerId']);
    }

    public function loginAttempts(): RepositoryInterface
    {
        return new JsonRepository('login_attempts', $this->directory, unique: ['key']);
    }

    public function positions(): RepositoryInterface
    {
        return new JsonRepository('positions', $this->directory, unique: [['departmentId', 'name']]);
    }

    /** Guards rules that span the collections above. */
    public function integrityLock(): IntegrityLock
    {
        return new FileIntegrityLock($this->directory);
    }

    public function roles(): RepositoryInterface
    {
        return new JsonRepository('roles', $this->directory, unique: ['name']);
    }

    public function sessions(): RepositoryInterface
    {
        return new JsonRepository('sessions', $this->directory, unique: ['tokenHash']);
    }

    public function users(): RepositoryInterface
    {
        return new JsonRepository('users', $this->directory, unique: ['email']);
    }
}
