# Job Poster - Blogger Automation System

Automatically post jobs to Google Blogger with scheduling and anti-spam protection.

## Features

- Google Blogger API integration
- Job management with CRUD operations
- Automated scheduling with anti-spam measures
- Batch posting capabilities
- Duplicate prevention system

## Installation

1. Clone this repository
2. Run `composer install`
3. Create database and import schema:

   ```sql
   CREATE TABLE offres (
       id INT PRIMARY KEY AUTO_INCREMENT,
       profession VARCHAR(255),
       reference VARCHAR(255),
       activité VARCHAR(255),
       region VARCHAR(100),
       status VARCHAR(100),
       nb_poste INT,
       date_post DATE,
       description TEXT,
       link TEXT,
       job_status ENUM('active', 'inactive', 'draft') DEFAULT 'active',
       posted BOOLEAN DEFAULT FALSE,
       scheduled_time DATETIME NULL
   );