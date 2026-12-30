#pragma once

#include "DigitalModeSstv.h"
#include <optional>

namespace LatryDigital {

struct Robot36ReceivedImage {
    std::vector<uint8_t> rgb;
    int decodedLines = 0;
    int synchronizedLines = 0;
    int invalidPixels = 0;
};

std::optional<Robot36ReceivedImage>
decodeRobot36(const std::vector<float>& pcm);

}
