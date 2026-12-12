#!/bin/bash
# Sourced by the MySQL entrypoint once, when the volume is initialised (so the file must not be executable).
# Creates a separate database for the test suite.
docker_process_sql --database=mysql <<-SQL
    CREATE DATABASE IF NOT EXISTS \`testing\`;
    GRANT ALL PRIVILEGES ON \`testing\`.* TO '${MYSQL_USER}'@'%';
SQL
