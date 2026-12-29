-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Tempo de geração: 29/12/2026 às 06:48
-- Versão do servidor: 10.4.32-MariaDB
-- Versão do PHP: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Banco de dados: `opencode_php`
--

-- --------------------------------------------------------

--
-- Estrutura para tabela `messages`
--

CREATE TABLE `messages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `session_id` char(16) NOT NULL,
  `run_id` char(16) DEFAULT NULL,
  `role` varchar(16) NOT NULL,
  `content` longtext DEFAULT NULL,
  `tool_calls` longtext DEFAULT NULL,
  `tool_call_id` varchar(80) DEFAULT NULL,
  `tool_name` varchar(80) DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  `created_at` datetime(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estrutura para tabela `runs`
--

CREATE TABLE `runs` (
  `id` char(16) NOT NULL,
  `session_id` char(16) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'queued',
  `error` text DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estrutura para tabela `sessions`
--

CREATE TABLE `sessions` (
  `id` char(16) NOT NULL,
  `title` varchar(200) NOT NULL,
  `workspace` varchar(500) NOT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estrutura para tabela `settings`
--

CREATE TABLE `settings` (
  `k` varchar(64) NOT NULL,
  `v` longtext NOT NULL,
  `updated_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Despejando dados para a tabela `settings`
--

INSERT INTO `settings` (`k`, `v`, `updated_at`) VALUES
('allow_commands', '1', '2026-12-26 19:17:03'),
('base_url', 'https://api.llm7.io/v1', '2026-12-26 19:17:03'),
('blocked_commands', 'format ,shutdown,diskpart,bcdedit,reg delete,del /s,del /q,rd /s,rmdir /s,rm -rf /,mkfs,dd if=,:(){', '2026-12-26 19:17:03'),
('command_timeout', '60', '2026-12-26 19:17:03'),
('max_steps', '20', '2026-12-26 19:17:03'),
('max_tokens', '', '2026-12-26 19:17:03'),
('model', 'gemma4:31b', '2026-12-26 19:17:03'),
('php_bin', '', '2026-12-26 19:17:03'),
('provider', 'llm7', '2026-12-26 19:17:03'),
('system_prompt_extra', '', '2026-12-26 19:17:03'),
('temperature', '0.2', '2026-12-26 19:17:03'),
('workspace', 'C:/xampp/htdocs/mvc - Copia', '2026-12-26 19:17:03'),
('workspace_root', 'C:/xampp/htdocs', '2026-12-26 19:17:03');

--
-- Índices para tabelas despejadas
--

--
-- Índices de tabela `messages`
--
ALTER TABLE `messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_messages_session` (`session_id`,`id`),
  ADD KEY `idx_messages_run` (`run_id`);

--
-- Índices de tabela `runs`
--
ALTER TABLE `runs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_runs_session` (`session_id`,`created_at`);

--
-- Índices de tabela `sessions`
--
ALTER TABLE `sessions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_sessions_updated` (`updated_at`);

--
-- Índices de tabela `settings`
--
ALTER TABLE `settings`
  ADD PRIMARY KEY (`k`);

--
-- AUTO_INCREMENT para tabelas despejadas
--

--
-- AUTO_INCREMENT de tabela `messages`
--
ALTER TABLE `messages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=25;

--
-- Restrições para tabelas despejadas
--

--
-- Restrições para tabelas `messages`
--
ALTER TABLE `messages`
  ADD CONSTRAINT `fk_messages_session` FOREIGN KEY (`session_id`) REFERENCES `sessions` (`id`) ON DELETE CASCADE;

--
-- Restrições para tabelas `runs`
--
ALTER TABLE `runs`
  ADD CONSTRAINT `fk_runs_session` FOREIGN KEY (`session_id`) REFERENCES `sessions` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
