# ERP PT Rona Kopi Riau

A web-based Enterprise Resource Planning (ERP) system developed for **PT Rona Kopi Riau** to support and integrate business operations from sales and purchasing to inventory, manufacturing, and accounting.

## 📌 Project Overview

This project provides an integrated ERP interface for managing the main operational processes of PT Rona Kopi Riau.

The system is designed to connect business activities across several modules, allowing transactions and operational data to be managed in one application.

## 🚀 Features

### Sales & CRM
- Customer management
- Sales Order creation
- Customer credit limit monitoring
- Sales discount control
- Stock reservation
- Delivery validation
- Invoice creation
- Customer payment registration

### Purchase
- Purchase Order creation
- Vendor management
- Purchase quantity tracking
- Goods receipt
- Quality Control inspection
- Accepted and rejected quantity tracking
- Vendor Bill creation
- Vendor payment registration

### Inventory
- Stock on Hand monitoring
- Reserved stock monitoring
- Available stock calculation
- Product and SKU management
- Warehouse/location management
- Inventory value tracking

### Manufacturing
- Manufacturing Order
- Bill of Materials (BOM)
- Raw material consumption
- Finished goods production
- Production cost calculation
- Stock update after production

### Accounting
- General ledger
- Customer Accounts Receivable
- Vendor Accounts Payable
- Invoice posting
- Payment recording
- Vendor Bill posting
- Manual Journal Entry
- Accounting transaction monitoring

### Dashboard
- Inventory value
- Accounts Receivable
- Accounts Payable
- Bank balance
- Operational summary

### Access Control
The application provides different access levels for:

- **Master** — Full system access
- **Sales** — CRM and Sales
- **Warehouse** — Inventory and Purchase
- **Procurement** — Purchase, Products, and Contacts
- **Finance** — Accounting, Dashboard, and Contacts
- **Production** — Manufacturing and Inventory

## 🛠️ Technologies

### Frontend
- HTML5
- JavaScript
- Tailwind CSS
- Lucide Icons

### Backend
- PHP 8.2
- PDO
- MySQL / MariaDB

### Deployment
- Docker
- Apache
- Render

## 📂 Project Structure

```text
erp-ptrona/
├── RonaKopi_CRM_API_Patch/
│   ├── api_accounting.php
│   └── rona_kopi_patch/
│       ├── index.html
│       ├── api.php
│       └── ...
│
├── Dockerfile
├── db.php
├── php.ini
├── README_RENDER.txt
└── README.md
```

## ⚙️ Local Setup

### Requirements

Before running the application, make sure you have:

- PHP 8.2 or later
- MySQL / MariaDB
- Apache or another PHP-compatible web server
- Git
- Docker (optional)

### 1. Clone the Repository

```bash
git clone https://github.com/jesslynxie/erp-ptrona.git
cd erp-ptrona
```

### 2. Configure the Database

The application uses MySQL/MariaDB through PDO.

Database connection settings can be configured using the following environment variables:

```env
DB_HOST=
DB_PORT=3306
DB_NAME=db_erp_rona
DB_USER=
DB_PASS=
```

For local development, the default configuration can also be used when appropriate.

### 3. Run the Application

The application can be run through a PHP/Apache environment or using Docker.

## 🐳 Docker Setup

The repository includes a `Dockerfile` based on PHP 8.2 with Apache.

The Docker configuration installs:

- `pdo_mysql`
- `mbstring`

and configures the PHP upload settings required by the application.

To build the Docker image:

```bash
docker build -t erp-ptrona .
```

To run the container:

```bash
docker run -p 8080:80 erp-ptrona
```

The application can then be accessed through:

```text
http://localhost:8080
```

## 🌐 Render Deployment

The project is configured to run on Render using Docker.

### Runtime

```text
Docker
```

The application uses Apache from the Docker image, so a separate PHP start command is not required.

### Required Environment Variables

Configure the following variables in Render:

```env
DB_HOST=
DB_PORT=3306
DB_NAME=db_erp_rona
DB_USER=
DB_PASS=
```

For the KYC functionality, the application may also require:

```env
ERP_KYC_KEY=
ERP_KYC_PEPPER=
```

These values should be configured as secure environment variables and should not be committed to the repository.

## 🔐 Security

Sensitive configuration such as database credentials and application secrets should be stored through environment variables.

Do not commit the following information directly to the repository:

- Database passwords
- API keys
- KYC secrets
- Other authentication credentials

## 🔄 Main Business Flow

The main operational flow of the ERP can be summarized as:

```text
CRM / Customer
      ↓
Sales Order
      ↓
Stock Reservation
      ↓
Delivery
      ↓
Invoice
      ↓
Payment
      ↓
Accounting
```

For procurement:

```text
Purchase Order
      ↓
Goods Receipt
      ↓
Quality Control
      ↓
Accepted Stock
      ↓
Inventory
      ↓
Vendor Bill
      ↓
Vendor Payment
```

For manufacturing:

```text
Manufacturing Order
      ↓
BOM & Raw Materials
      ↓
Material Consumption
      ↓
Production
      ↓
Finished Goods
      ↓
Inventory
```

## 📋 Project Scope

The project focuses on integrating core ERP operations including:

- Customer and product management
- Sales and CRM
- Purchasing
- Inventory management
- Manufacturing
- Accounting
- Payment processing
- Role-based access
- Operational dashboards

## 👥 Team

**Group 03**

ERP Project — PT Rona Kopi Riau
