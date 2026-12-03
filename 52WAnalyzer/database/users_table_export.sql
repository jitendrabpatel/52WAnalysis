-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: 127.0.0.1    Database: investingiq
-- ------------------------------------------------------
-- Server version	10.4.32-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'free_trial',
  `subscription_tier` varchar(20) NOT NULL DEFAULT 'FREE',
  `subscription_status` varchar(20) NOT NULL DEFAULT 'TRIALING',
  `billing_cycle` varchar(20) NOT NULL DEFAULT 'MONTHLY',
  `trial_ends_at` timestamp NULL DEFAULT NULL,
  `subscription_ends_at` timestamp NULL DEFAULT NULL,
  `razorpay_customer_id` varchar(100) DEFAULT NULL,
  `remember_token` varchar(100) DEFAULT NULL,
  `current_device_token` char(64) DEFAULT NULL,
  `created_by_admin_id` bigint(20) unsigned DEFAULT NULL,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `credit_balance` int(10) unsigned NOT NULL DEFAULT 0,
  `insights_scanned_on` date DEFAULT NULL,
  `google_id` varchar(64) DEFAULT NULL,
  `phone_verified_at` timestamp NULL DEFAULT NULL,
  `last_login_at` timestamp NULL DEFAULT NULL,
  `display_preferences` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`display_preferences`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  UNIQUE KEY `users_google_id_unique` (`google_id`),
  KEY `users_created_by_admin_id_foreign` (`created_by_admin_id`),
  CONSTRAINT `users_created_by_admin_id_foreign` FOREIGN KEY (`created_by_admin_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=21 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES (1,'AlgoDhara Admin','admin@algodhara.com','+91 98765 00001',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','admin','ELITE','ACTIVE','ANNUAL',NULL,'2031-11-26 11:01:49',NULL,'hqN0ZZm9ZynGPWgSrLFhUrCdtEnQr4KGkuyfN82L0QvJcQ8b7rWrEGI6l7jA',NULL,NULL,0,'2026-09-20 06:55:31','2026-12-02 21:15:52',0,'2026-12-03',NULL,NULL,'2026-12-02 21:15:52',NULL),(2,'Rajesh Sharma (Elite)','elite@algodhara.com','+91 98765 00002',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','elite','ELITE','ACTIVE','ANNUAL',NULL,'2027-08-20 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(3,'Pooja Patel (Pro)','pro@algodhara.com','+91 98765 00003',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','pro','PRO','ACTIVE','MONTHLY',NULL,'2026-10-08 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(4,'Vikram Mehta (Starter)','starter@algodhara.com','+91 98765 00004',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','starter','STARTER','ACTIVE','MONTHLY',NULL,'2026-10-15 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(5,'Amit Verma (Trial)','trial@algodhara.com','+91 98765 00005',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','free_trial','FREE','TRIALING','MONTHLY','2026-09-25 06:58:01','2026-09-25 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(6,'Sanjay Shah (Expired)','expired@algodhara.com','+91 98765 00006',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','guest','FREE','EXPIRED','MONTHLY','2026-09-12 06:58:01','2026-09-12 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(7,'Kavita Deshmukh','kavita.deshmukh@gmail.com','+91 98000 00010',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','elite','ELITE','ACTIVE','ANNUAL',NULL,'2027-02-20 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(8,'Anil Kapoor','anil.kapoor.trader@yahoo.com','+91 98000 00011',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','pro','PRO','ACTIVE','ANNUAL',NULL,'2027-06-20 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(9,'Sneha Reddy','sneha.reddy@outlook.com','+91 98000 00012',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','pro','PRO','ACTIVE','MONTHLY',NULL,'2027-06-20 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(10,'Rohit Gupta','rohit.gupta@quantindia.com','+91 98000 00013',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','elite','ELITE','ACTIVE','MONTHLY',NULL,'2027-05-20 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(11,'Manoj Singh','manoj.singh@gmail.com','+91 98000 00014',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','starter','STARTER','ACTIVE','ANNUAL',NULL,'2027-03-20 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(12,'Deepa Nair','deepa.nair@financials.in','+91 98000 00015',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','starter','STARTER','ACTIVE','MONTHLY',NULL,'2026-11-20 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(13,'Tarun Bhatia','tarun.bhatia@algohedge.com','+91 98000 00016',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','free_trial','FREE','TRIALING','MONTHLY','2026-09-24 06:58:01','2026-09-24 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(14,'Gaurav Joshi','gaurav.joshi@gmail.com','+91 98000 00017',NULL,'$2y$12$KiZPuGRC6fkhYKnHXJ5Pj.KbylhQaOWplQn45LXSyQ.eC2pUPmWiK','guest','FREE','EXPIRED','MONTHLY',NULL,'2026-09-17 06:58:01',NULL,NULL,NULL,NULL,0,'2026-09-20 06:58:01','2026-09-20 06:58:01',0,NULL,NULL,NULL,NULL,NULL),(20,'JITENDRAKUMAR BABULAL PATEL','jitendrabpatel@gmail.com','+917990229369','2026-12-02 13:36:15','$2y$12$WG/5o/LPnoEZ1AQDjyTKjusFzKHP/XPDKPtZmUJ1mmVPMNtDmak8C','starter','STARTER','ACTIVE','MONTHLY',NULL,'2027-01-02 13:42:05',NULL,NULL,'bdc0f03f92062893ff7125c4eacd98a5462e7018eefcc18f23122466280b8286',NULL,0,'2026-12-02 13:36:15','2026-12-02 13:42:05',0,NULL,NULL,NULL,'2026-12-02 13:36:15',NULL);
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-03  8:22:42
