# SACCO Management System

A comprehensive web-based Savings and Credit Cooperative Organization (SACCO) Management System developed using PHP and MySQL. The system is designed to automate SACCO operations by providing secure member management, savings and loan administration, financial reporting, and administrative tools through a centralized platform.

The application streamlines day-to-day SACCO activities while improving transparency, accountability, and operational efficiency.

---

# Overview

The SACCO Management System provides an integrated solution for managing cooperative societies of all sizes. It enables administrators and staff to manage members, savings, loans, shares, transactions, repayments, and financial reports from a single application.

The system incorporates modern security practices, audit logging, and role-based access control to ensure data integrity and secure access to sensitive financial information.

---

# Features

## Member Management

- Member registration
- Member profile management
- Member status management
- Next of kin information
- Member account history
- Membership approval

---

## Savings Management

- Savings deposits
- Savings withdrawals
- Savings balance tracking
- Transaction history
- Interest calculation support
- Account statements

---

## Loan Management

- Loan application
- Loan approval workflow
- Loan disbursement
- Repayment schedules
- Loan installments
- Outstanding loan tracking
- Loan arrears monitoring
- Loan status management

---

## Share Management

- Member share purchases
- Share balance management
- Share history
- Dividend preparation support

---

## Financial Transactions

- Cash deposits
- Cash withdrawals
- Internal transfers
- Receipts generation
- Transaction history
- Payment verification

---

## Accounting

- Income tracking
- Expense management
- General financial reports
- Trial balance support
- Cash flow monitoring

---

## User Management

- User registration
- Role assignment
- Account activation
- Account suspension
- Password management
- User activity monitoring

---

## Role-Based Access Control

The system supports multiple user roles, including:

- System Administrator
- SACCO Manager
- Accountant
- Loan Officer
- Teller
- Member

Each role has permissions tailored to its responsibilities.

---

## Reports

- Member Reports
- Savings Reports
- Loan Reports
- Loan Repayment Reports
- Arrears Reports
- Share Reports
- Income Reports
- Expense Reports
- Financial Statements
- Transaction Reports

Reports can be exported for further analysis and record keeping.

---

## Dashboard

The dashboard provides an overview of SACCO performance, including:

- Total Members
- Active Loans
- Total Savings
- Share Capital
- Monthly Income
- Monthly Expenses
- Recent Transactions
- Loan Arrears
- Pending Loan Applications

---

## Notifications

- Loan approval notifications
- Payment reminders
- Loan due reminders
- Deposit confirmations
- Withdrawal notifications
- System alerts

---

## Security Features

- Secure user authentication
- Password hashing
- Session management
- Role-based authorization
- CSRF protection
- Input validation
- SQL injection prevention
- XSS protection
- Audit logging
- Secure file uploads

---

# Technologies Used

- PHP
- MySQL
- HTML5
- CSS3
- Bootstrap
- JavaScript
- AJAX
- Apache Web Server

---

# Project Structure

```
sacco-management-system/
│
├── actions/
├── assets/
├── config/
├── database/
├── includes/
├── logs/
├── public/
├── src/
├── uploads/
├── vendor/
├── index.php
├── composer.json
├── README.md
└── .env
```

---

# Installation

## Requirements

- PHP 8.1 or later
- MySQL 8.0+ or MariaDB
- Apache Web Server
- Composer
- XAMPP, Laragon, or LAMP/WAMP

---

## Installation Steps

### 1. Clone the repository

```bash
git clone https://github.com/robert4techie/sacco-management-system.git
```

### 2. Navigate into the project

```bash
cd sacco-management-system
```

### 3. Install dependencies

```bash
composer install
```

### 4. Create the environment file

```bash
cp .env.example .env
```

Update your database credentials in the `.env` file.

---

### 5. Create the database

Create a MySQL database and import the provided SQL file.

```text
database.sql
```

---

### 6. Start your web server

Launch Apache and MySQL.

---

### 7. Access the application

```
http://localhost/sacco-management-system
```

---

# System Requirements

- PHP 8.1+
- MySQL 8.0+
- Composer
- Apache Web Server
- Modern web browser

---

# Future Enhancements

- Mobile application
- Mobile Money integration
- Online loan applications
- SMS notifications
- Email notifications
- Digital member onboarding
- QR code payments
- Multi-branch support
- REST API
- Advanced analytics dashboard
- Cloud deployment
- Automated backups
- Two-factor authentication for all users

---

# License

This project is intended for educational, demonstration, and portfolio purposes.

---

# Author

**Tumwesige Robertson **

Bachelor of Information Technology

GitHub: https://github.com/robert4techie

Email: robertsontumwesige1@gmail.com
