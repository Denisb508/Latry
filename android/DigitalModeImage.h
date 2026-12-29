#pragma once

#include <QByteArray>
#include <QString>
#include <QUrl>

namespace LatryDigital {

QByteArray loadRobot36Rgb(
    const QUrl& url, QString* error = nullptr);

}
