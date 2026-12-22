#!/usr/bin/env bash
# Create user and database
sudo -u postgres psql -c "CREATE USER psm WITH ENCRYPTED PASSWORD 'psm-dev-password';"
sudo -u postgres psql -c "CREATE DATABASE psm OWNER psm;"
