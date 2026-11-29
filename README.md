# SanCore POS

SanCore POS is SanCore Systems' point-of-sale and inventory management application. This repository contains the Laravel foundation for business configuration, access control, sales, purchasing, payments and stock management.

## Get started

1. Install XAMPP with PHP 8.2 and MariaDB, Composer 2, Git, Node.js 24 LTS, and npm 11.20.0. Confirm PHP on your PATH is the XAMPP executable.
2. Clone the repository, start MariaDB in XAMPP and follow [local setup](docs/development/local-setup.md) to provision the database, set up the environment and start Laravel and Vite.
3. Follow [testing](docs/development/testing.md) to provision the dedicated test account and run the same checks as CI.

The lock files define the dependency versions. The foundation uses Laravel 12.74, React and React DOM 19.3, TypeScript 7.0, Vite 7.3 and Tailwind CSS 4.3. Local development uses XAMPP MariaDB 10.4. CI and the intended production database use MySQL 8.4 with InnoDB.

## Project documentation

- [Architecture overview](docs/architecture/overview.md)
- [Module boundaries](docs/architecture/module-boundaries.md)
- [Database and posting conventions](docs/architecture/database-conventions.md)
- [Security and logging](docs/architecture/security-and-logging.md)
- [Identity and access](docs/architecture/identity-and-access.md)
- [Business setup acceptance](docs/development/business-setup-acceptance.md)
- [IAM acceptance](docs/development/identity-acceptance.md)
- [Contributing and review](CONTRIBUTING.md)
- [Coding standards](docs/development/coding-standards.md)
- [POS requirement diagrams](docs/diagrams/POS)
