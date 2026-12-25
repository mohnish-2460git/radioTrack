-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 25, 2026 at 05:25 AM
-- Server version: 10.4.28-MariaDB
-- PHP Version: 8.2.4

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `radiotrack_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `guests`
--

CREATE TABLE `guests` (
  `guest_id` int(11) NOT NULL,
  `guest_name` varchar(100) NOT NULL,
  `category` enum('celebrity','award_achiever','other') NOT NULL,
  `achievement` varchar(255) DEFAULT NULL,
  `contact_person` varchar(100) DEFAULT NULL,
  `contact_phone` varchar(20) DEFAULT NULL,
  `contact_email` varchar(100) DEFAULT NULL,
  `photo` varchar(255) DEFAULT NULL,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `guests`
--

INSERT INTO `guests` (`guest_id`, `guest_name`, `category`, `achievement`, `contact_person`, `contact_phone`, `contact_email`, `photo`, `notes`) VALUES
(1, 'Nani', 'celebrity', 'Upcoming Movie', 'Abdul Malik', '01134526789', 'abdulmalik22@gmail.com', 'd1b4405865b8b90db8babf9737ef5d63.jpg', 'Need to use English'),
(2, 'AK', 'celebrity', 'MotoGP', 'Malik', '01134526789', 'malik@gmail.com', 'f85b6590d8fec06d341d5c0e7ad9c10a.png', '');

-- --------------------------------------------------------

--
-- Table structure for table `guest_availability`
--

CREATE TABLE `guest_availability` (
  `guest_avail_id` int(11) NOT NULL,
  `guest_id` int(11) NOT NULL,
  `available_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `guest_availability`
--

INSERT INTO `guest_availability` (`guest_avail_id`, `guest_id`, `available_date`, `start_time`, `end_time`) VALUES
(1, 1, '2026-12-25', '12:00:00', '13:30:00'),
(2, 2, '2026-12-28', '20:10:00', '22:10:00');

-- --------------------------------------------------------

--
-- Table structure for table `interview_sessions`
--

CREATE TABLE `interview_sessions` (
  `session_id` int(11) NOT NULL,
  `guest_id` int(11) NOT NULL,
  `rj_id` int(11) NOT NULL,
  `technician_id` int(11) NOT NULL,
  `session_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `status` enum('scheduled','completed','cancelled','rescheduled') DEFAULT 'scheduled',
  `original_rj_id` int(11) DEFAULT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `interview_sessions`
--

INSERT INTO `interview_sessions` (`session_id`, `guest_id`, `rj_id`, `technician_id`, `session_date`, `start_time`, `end_time`, `status`, `original_rj_id`, `created_by`, `created_at`) VALUES
(1, 1, 2, 3, '2026-12-25', '12:30:00', '13:30:00', 'scheduled', 1, 1, '2026-12-24 11:58:09'),
(2, 2, 2, 3, '2026-12-28', '20:10:00', '22:10:00', 'scheduled', NULL, 1, '2026-12-25 01:36:12');

-- --------------------------------------------------------

--
-- Table structure for table `leave_requests`
--

CREATE TABLE `leave_requests` (
  `leave_id` int(11) NOT NULL,
  `staff_id` int(11) NOT NULL,
  `session_id` int(11) NOT NULL,
  `leave_type` enum('medical','emergency') NOT NULL,
  `reason` text DEFAULT NULL,
  `mc_file` varchar(255) DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `replacement_staff_id` int(11) DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `submitted_at` datetime DEFAULT current_timestamp(),
  `reviewed_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `leave_requests`
--

INSERT INTO `leave_requests` (`leave_id`, `staff_id`, `session_id`, `leave_type`, `reason`, `mc_file`, `status`, `replacement_staff_id`, `reviewed_by`, `submitted_at`, `reviewed_at`) VALUES
(1, 1, 1, 'medical', '', 'c1a001565cec52823772f24a7792f67c.jpg', 'approved', 2, 1, '2026-12-24 14:49:13', '2026-12-24 14:59:54');

-- --------------------------------------------------------

--
-- Table structure for table `prep_tasks`
--

CREATE TABLE `prep_tasks` (
  `task_id` int(11) NOT NULL,
  `session_id` int(11) NOT NULL,
  `task_title` varchar(150) NOT NULL,
  `task_notes` text DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `status` enum('pending','in_progress','submitted','approved') DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `review_comment` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `prep_tasks`
--

INSERT INTO `prep_tasks` (`task_id`, `session_id`, `task_title`, `task_notes`, `due_date`, `status`, `reviewed_by`, `review_comment`) VALUES
(1, 1, 'Research the guest', 'Nani is the well-known celebrity in Indian Cinema.', '2026-12-24', 'approved', 1, 'Nice, search more on it'),
(2, 1, 'Draft interview questions', 'What\'s your secret of the success ?', '2026-12-24', 'submitted', NULL, NULL),
(3, 1, 'Submit questions for producer review', '', '2026-12-24', 'pending', NULL, NULL),
(4, 1, 'Research about his notable work', '', '2026-12-24', 'pending', NULL, NULL),
(5, 2, 'Research the guest', '', '2026-12-25', 'pending', NULL, NULL),
(6, 2, 'Draft interview questions', '', '2026-12-26', 'pending', NULL, NULL),
(7, 2, 'Submit questions for producer review', '', '2026-12-27', 'pending', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `rj_availability`
--

CREATE TABLE `rj_availability` (
  `availability_id` int(11) NOT NULL,
  `staff_id` int(11) NOT NULL,
  `available_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `status` enum('available','unavailable') DEFAULT 'available'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `rj_availability`
--

INSERT INTO `rj_availability` (`availability_id`, `staff_id`, `available_date`, `start_time`, `end_time`, `status`) VALUES
(2, 2, '2026-12-25', '12:00:00', '15:00:00', 'available'),
(3, 2, '2026-12-28', '20:10:00', '22:10:00', 'available');

-- --------------------------------------------------------

--
-- Table structure for table `rotation_list`
--

CREATE TABLE `rotation_list` (
  `rotation_id` int(11) NOT NULL,
  `staff_id` int(11) NOT NULL,
  `rotation_order` int(11) NOT NULL,
  `last_assigned_date` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `rotation_list`
--

INSERT INTO `rotation_list` (`rotation_id`, `staff_id`, `rotation_order`, `last_assigned_date`, `is_active`) VALUES
(1, 1, 1, '2026-12-25', 1),
(2, 2, 2, '2026-12-28', 1);

-- --------------------------------------------------------

--
-- Table structure for table `staff`
--

CREATE TABLE `staff` (
  `staff_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `staff_type` enum('rj','technician') NOT NULL,
  `experience_level` enum('junior','senior','expert') NOT NULL,
  `years_experience` int(11) DEFAULT 0,
  `skills` varchar(255) DEFAULT NULL,
  `photo` varchar(255) DEFAULT NULL,
  `status` enum('active','inactive') DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `staff`
--

INSERT INTO `staff` (`staff_id`, `user_id`, `full_name`, `phone`, `staff_type`, `experience_level`, `years_experience`, `skills`, `photo`, `status`) VALUES
(1, 2, 'Mohnish Menon', '01876543821', 'rj', 'senior', 8, 'High Communication Skills', NULL, 'active'),
(2, 3, 'Manoj', '01976543822', 'rj', 'senior', 10, 'High Communication Skills', NULL, 'active'),
(3, 4, 'Guna', '0123456765', 'technician', 'senior', 10, 'Expert in Sound Engineering', NULL, 'active');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `user_id` int(11) NOT NULL,
  `email` varchar(100) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','producer','rj','technician') NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `reset_requested_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`user_id`, `email`, `password_hash`, `role`, `created_at`, `must_change_password`, `reset_requested_at`) VALUES
(1, 'admin@radioTrack.local', '$2y$10$R5Jh0TSK6bGhx9owhCm5x.L1QlVDlKtJbp.oOpv0GBn1PABullVle', 'admin', '2026-12-22 12:11:25', 0, NULL),
(2, 'mohnish2500@gmail.com', '$2y$10$9ojWVYv9v4EsZLwVvK0pfOmZy5gNyyWFDw5WBhuPNhEou0FptK16u', 'rj', '2026-12-24 01:15:54', 0, NULL),
(3, 'manoj22@gmail.com', '$2y$10$KpRc.SSc2sdQzPO6l7XoZemaDnpFUWUQRoe98dPXBEye5eqRh.bwy', 'rj', '2026-12-24 02:24:07', 0, NULL),
(4, 'guna10@gmail.com', '$2y$10$zHG39djSco66HeJtt5fpm.QeoFoO4Rpg3EErkhotTRo4a16a3RJmy', 'technician', '2026-12-24 11:57:25', 0, NULL);

--
-- Indexes for dumped tables
--

--
-- Indexes for table `guests`
--
ALTER TABLE `guests`
  ADD PRIMARY KEY (`guest_id`);

--
-- Indexes for table `guest_availability`
--
ALTER TABLE `guest_availability`
  ADD PRIMARY KEY (`guest_avail_id`),
  ADD KEY `guest_id` (`guest_id`);

--
-- Indexes for table `interview_sessions`
--
ALTER TABLE `interview_sessions`
  ADD PRIMARY KEY (`session_id`),
  ADD KEY `guest_id` (`guest_id`),
  ADD KEY `rj_id` (`rj_id`),
  ADD KEY `technician_id` (`technician_id`),
  ADD KEY `original_rj_id` (`original_rj_id`),
  ADD KEY `created_by` (`created_by`);

--
-- Indexes for table `leave_requests`
--
ALTER TABLE `leave_requests`
  ADD PRIMARY KEY (`leave_id`),
  ADD KEY `staff_id` (`staff_id`),
  ADD KEY `session_id` (`session_id`),
  ADD KEY `replacement_staff_id` (`replacement_staff_id`),
  ADD KEY `reviewed_by` (`reviewed_by`);

--
-- Indexes for table `prep_tasks`
--
ALTER TABLE `prep_tasks`
  ADD PRIMARY KEY (`task_id`),
  ADD KEY `session_id` (`session_id`),
  ADD KEY `reviewed_by` (`reviewed_by`);

--
-- Indexes for table `rj_availability`
--
ALTER TABLE `rj_availability`
  ADD PRIMARY KEY (`availability_id`),
  ADD KEY `staff_id` (`staff_id`);

--
-- Indexes for table `rotation_list`
--
ALTER TABLE `rotation_list`
  ADD PRIMARY KEY (`rotation_id`),
  ADD UNIQUE KEY `staff_id` (`staff_id`);

--
-- Indexes for table `staff`
--
ALTER TABLE `staff`
  ADD PRIMARY KEY (`staff_id`),
  ADD UNIQUE KEY `user_id` (`user_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`user_id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `guests`
--
ALTER TABLE `guests`
  MODIFY `guest_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `guest_availability`
--
ALTER TABLE `guest_availability`
  MODIFY `guest_avail_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `interview_sessions`
--
ALTER TABLE `interview_sessions`
  MODIFY `session_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `leave_requests`
--
ALTER TABLE `leave_requests`
  MODIFY `leave_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `prep_tasks`
--
ALTER TABLE `prep_tasks`
  MODIFY `task_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `rj_availability`
--
ALTER TABLE `rj_availability`
  MODIFY `availability_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `rotation_list`
--
ALTER TABLE `rotation_list`
  MODIFY `rotation_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `staff`
--
ALTER TABLE `staff`
  MODIFY `staff_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `user_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `guest_availability`
--
ALTER TABLE `guest_availability`
  ADD CONSTRAINT `guest_availability_ibfk_1` FOREIGN KEY (`guest_id`) REFERENCES `guests` (`guest_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `interview_sessions`
--
ALTER TABLE `interview_sessions`
  ADD CONSTRAINT `interview_sessions_ibfk_1` FOREIGN KEY (`guest_id`) REFERENCES `guests` (`guest_id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `interview_sessions_ibfk_2` FOREIGN KEY (`rj_id`) REFERENCES `staff` (`staff_id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `interview_sessions_ibfk_3` FOREIGN KEY (`technician_id`) REFERENCES `staff` (`staff_id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `interview_sessions_ibfk_4` FOREIGN KEY (`original_rj_id`) REFERENCES `staff` (`staff_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `interview_sessions_ibfk_5` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON UPDATE CASCADE;

--
-- Constraints for table `leave_requests`
--
ALTER TABLE `leave_requests`
  ADD CONSTRAINT `leave_requests_ibfk_1` FOREIGN KEY (`staff_id`) REFERENCES `staff` (`staff_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `leave_requests_ibfk_2` FOREIGN KEY (`session_id`) REFERENCES `interview_sessions` (`session_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `leave_requests_ibfk_3` FOREIGN KEY (`replacement_staff_id`) REFERENCES `staff` (`staff_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `leave_requests_ibfk_4` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `prep_tasks`
--
ALTER TABLE `prep_tasks`
  ADD CONSTRAINT `prep_tasks_ibfk_1` FOREIGN KEY (`session_id`) REFERENCES `interview_sessions` (`session_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `prep_tasks_ibfk_2` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `rj_availability`
--
ALTER TABLE `rj_availability`
  ADD CONSTRAINT `rj_availability_ibfk_1` FOREIGN KEY (`staff_id`) REFERENCES `staff` (`staff_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `rotation_list`
--
ALTER TABLE `rotation_list`
  ADD CONSTRAINT `rotation_list_ibfk_1` FOREIGN KEY (`staff_id`) REFERENCES `staff` (`staff_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `staff`
--
ALTER TABLE `staff`
  ADD CONSTRAINT `staff_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
