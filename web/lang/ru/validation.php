<?php

declare(strict_types=1);

// Russian messages for the rules the application uses. Rules not listed fall back to English (fallback_locale).
return [
    'accepted' => 'Нужно согласиться с полем «:attribute».',
    'array' => 'Поле «:attribute» должно быть списком.',
    'boolean' => 'Поле «:attribute» должно быть «да» или «нет».',
    'confirmed' => 'Значения поля «:attribute» не совпадают.',
    'current_password' => 'Неверный пароль.',
    'date' => 'Поле «:attribute» должно быть датой.',
    'email' => 'Укажите настоящий адрес почты.',
    'enum' => 'Выбрано недопустимое значение поля «:attribute».',
    'exists' => 'Выбрано недопустимое значение поля «:attribute».',
    'file' => 'Поле «:attribute» должно быть файлом.',
    'in' => 'Выбрано недопустимое значение поля «:attribute».',
    'integer' => 'Поле «:attribute» должно быть целым числом.',
    'max' => [
        'array' => 'В поле «:attribute» не больше :max элементов.',
        'file' => 'Файл «:attribute» не больше :max КиБ.',
        'numeric' => 'Поле «:attribute» не больше :max.',
        'string' => 'Поле «:attribute» не длиннее :max символов.',
    ],
    'min' => [
        'array' => 'В поле «:attribute» не меньше :min элементов.',
        'file' => 'Файл «:attribute» не меньше :min КиБ.',
        'numeric' => 'Поле «:attribute» не меньше :min.',
        'string' => 'Поле «:attribute» не короче :min символов.',
    ],
    'numeric' => 'Поле «:attribute» должно быть числом.',
    'password' => [
        'letters' => 'Пароль должен содержать хотя бы одну букву.',
        'mixed' => 'Пароль должен содержать строчные и заглавные буквы.',
        'numbers' => 'Пароль должен содержать хотя бы одну цифру.',
        'symbols' => 'Пароль должен содержать хотя бы один символ.',
        'uncompromised' => 'Этот пароль встречался в утечках. Выберите другой.',
    ],
    'regex' => 'Поле «:attribute» заполнено в неверном формате.',
    'required' => 'Заполните поле «:attribute».',
    'size' => [
        'string' => 'Поле «:attribute» должно содержать ровно :size символов.',
    ],
    'string' => 'Поле «:attribute» должно быть строкой.',
    'timezone' => 'Выберите часовой пояс из списка.',
    'unique' => 'Такое значение поля «:attribute» уже занято.',
    'url' => 'Поле «:attribute» должно быть адресом.',

    'attributes' => [
        'name' => 'имя',
        'email' => 'почта',
        'password' => 'пароль',
        'current_password' => 'текущий пароль',
        'locale' => 'язык',
        'timezone' => 'часовой пояс',
        'role' => 'роль',
        'code' => 'код',
        'recovery_code' => 'резервный код',
    ],
];
