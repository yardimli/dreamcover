@echo off
cd /d "%~dp0"
title DreamCover Voice Studio
venv\Scripts\python.exe -u worker.py
pause
