#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
ПАТЧ-8 (безопасность):
  1) Капчу обходим через CAPTCHA_BYPASS_TOKEN из окружения сервера,
     а не через убранный test_mode=1.
  2) Plaintext-пароли больше не попадают в JSON-отчёт.
  3) Креденшалы БД берутся из env (с fallback на admin/admin).
  4) Lock-файл удаляется в finally даже при падении.
"""

import sys
import io
import os
import json
import time
from datetime import datetime

import mysql.connector
from selenium import webdriver
from selenium.webdriver.common.by import By
from selenium.webdriver.support.ui import WebDriverWait
from selenium.webdriver.support import expected_conditions as EC
from selenium.common.exceptions import TimeoutException, WebDriverException


# Корректный UTF-8 в stdout
sys.stdout = io.TextIOWrapper(sys.stdout.buffer, encoding="utf-8")

DB_HOST = os.environ.get("DB_HOST", "localhost")
DB_USER = os.environ.get("DB_USER", "admin")
DB_PASS = os.environ.get("DB_PASS", "admin")
DB_NAME = os.environ.get("DB_NAME", "project_Konev")

BASE_URL = os.environ.get("BASE_URL", "http://localhost:8000")
BYPASS_TOKEN = os.environ.get("CAPTCHA_BYPASS_TOKEN", "")

SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
REPORT_FILE = os.path.join(SCRIPT_DIR, "selenium_report.json")
LOCK_FILE = os.path.join(SCRIPT_DIR, "selenium_running.lock")


def get_test_users():
    """Список тестовых пользователей. Пароль НЕ экспортируется."""
    try:
        conn = mysql.connector.connect(
            host=DB_HOST,
            user=DB_USER,
            password=DB_PASS,
            database=DB_NAME,
        )
        cursor = conn.cursor(dictionary=True)
        cursor.execute("SELECT login, password, role FROM `test_users`")
        users = cursor.fetchall()
        cursor.close()
        conn.close()
        return users
    except mysql.connector.Error as err:
        print(f"Ошибка БД: {err}")
        return []


def run_tests():
    if not BYPASS_TOKEN:
        print(
            "ОШИБКА: CAPTCHA_BYPASS_TOKEN не задан в окружении сервера. "
            "Тест прерван — обход капчи недоступен."
        )
        return

    users = get_test_users()
    if not users:
        print("Нет тестовых данных в таблице test_users.")
        return

    results = []
    options = webdriver.ChromeOptions()
    options.add_argument("--headless=new")
    options.add_argument("--no-sandbox")
    options.add_argument("--disable-dev-shm-usage")
    options.add_argument("--disable-gpu")
    options.add_argument("--window-size=1280,900")

    print("Запуск браузера Chrome...")
    driver = None
    try:
        driver = webdriver.Chrome(options=options)
        driver.implicitly_wait(3)

        for u in users:
            login = u["login"]
            password = u["password"]
            db_role = u["role"]
            print(f"Тестирование: {login}...", end=" ", flush=True)

            driver.get(f"{BASE_URL}/index.php")
            authorized = False
            session_role = None

            try:
                driver.find_element(By.ID, "login").send_keys(login)
                driver.find_element(By.ID, "password").send_keys(password)

                # Добавляем скрытое поле bypass-токена и сабмитим форму
                # программно (в обход JS-проверок пазла).
                js = (
                    "var f = document.getElementById('loginForm');"
                    "var h = document.createElement('input');"
                    "h.type='hidden'; h.name='captcha_bypass';"
                    "h.value=arguments[0]; f.appendChild(h);"
                    "f.submit();"
                )
                driver.execute_script(js, BYPASS_TOKEN)

                WebDriverWait(driver, 10).until(EC.url_contains("dashboard.php"))
                authorized = True

                role_element = driver.find_element(By.CSS_SELECTOR, ".role-badge")
                session_role = role_element.text.strip()
            except TimeoutException:
                authorized = False
            except Exception as e:
                print(f"\nОшибка: {e}")
                authorized = False

            role_match = authorized and session_role == db_role
            # ПАТЧ-8: password в отчёт НЕ пишется
            results.append(
                {
                    "login": login,
                    "db_role": db_role,
                    "authorized": authorized,
                    "session_role": session_role,
                    "role_match": role_match,
                    "timestamp": datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
                }
            )

            status = "УСПЕХ" if authorized else "ПРОВАЛ"
            match = "СОВПАЛО" if role_match else "НЕ СОВПАЛО"
            print(f"{status} (Роль: {match})")

            if authorized:
                driver.get(f"{BASE_URL}/logout.php")
                time.sleep(0.3)

    except WebDriverException as e:
        print(f"Ошибка Selenium: {e}")
    finally:
        if driver is not None:
            try:
                driver.quit()
            except Exception:
                pass
        if os.path.exists(LOCK_FILE):
            try:
                os.remove(LOCK_FILE)
            except OSError:
                pass

    with open(REPORT_FILE, "w", encoding="utf-8") as f:
        json.dump(results, f, ensure_ascii=False, indent=4)

    print(f"\nТестирование завершено. Отчёт сохранен в {REPORT_FILE}")


if __name__ == "__main__":
    run_tests()